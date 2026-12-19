<?php

declare(strict_types=1);

namespace App\Http\EventSubscriber;

use App\Domain\Exception\NotFoundException;
use App\Http\Exception\ApiProblemException;
use App\Http\Response\ApiResponseFactory;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\CriticalAlertNotifier;
use App\Infrastructure\Observability\SentryReporter;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ApiResponseFactory $responses,
        private ChannelLoggerFactory $loggers,
        private SentryReporter $sentry,
        private CriticalAlertNotifier $alerts,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onException', 0]];
    }

    public function onException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        $request = $event->getRequest();

        if ($exception instanceof ApiProblemException) {
            $status = $exception->statusCode;
            $code = $exception->errorCode;
            $message = $exception->publicMessage;
            $details = $exception->details;
        } elseif ($exception instanceof NotFoundException) {
            $status = 404;
            $code = 'NOT_FOUND';
            $message = $exception->getMessage();
            $details = [];
        } elseif ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();
            [$code, $message] = match ($status) {
                400 => ['BAD_REQUEST', 'Bad request.'],
                404 => ['NOT_FOUND', 'Resource not found.'],
                405 => ['METHOD_NOT_ALLOWED', 'Method is not allowed for this resource.'],
                413 => ['PAYLOAD_TOO_LARGE', 'Request body is too large.'],
                415 => ['UNSUPPORTED_MEDIA_TYPE', 'Unsupported media type.'],
                429 => ['RATE_LIMITED', 'Too many requests.'],
                default => $status >= 500
                    ? ['INTERNAL_ERROR', 'Internal server error.']
                    : ['HTTP_ERROR', 'Request could not be processed.'],
            };
            $details = [];
        } else {
            $status = 500;
            $code = 'INTERNAL_ERROR';
            $message = 'Internal server error.';
            $details = [];
        }

        $route = $request->attributes->get('_route');
        $context = [
            'status' => $status,
            'error_code' => $code,
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
            'route' => \is_string($route) ? $route : 'unmatched',
        ];

        try {
            $logger = $this->loggers->get('http');
            if ($status >= 500) {
                $context['exception'] = $exception;
                $logger->error('http.exception', $context);
            } elseif ($status >= 400 && 422 !== $status) {
                $logger->warning('http.exception', $context);
            } else {
                $logger->info('http.exception', $context);
            }
        } catch (\Throwable) {
            // Logging must not prevent the error response.
        }

        if ($status >= 500) {
            $this->sentry->report($exception, [
                'error_code' => $code,
                'http_method' => $request->getMethod(),
                'http_route' => \is_string($route) ? $route : 'unmatched',
            ], [
                'path' => $request->getPathInfo(),
            ]);
            $this->alerts->notify(
                'critical',
                'http.5xx.'.(\is_string($route) ? $route : 'unmatched'),
                'HTTP 5xx response produced by the application.',
                ['route' => \is_string($route) ? $route : 'unmatched', 'status' => $status],
            );
        }

        $response = $this->responses->error($code, $message, $details, $status);
        $response->headers->set('Cache-Control', 'no-store');
        $event->setResponse($response);
    }
}
