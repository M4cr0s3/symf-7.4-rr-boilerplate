<?php

declare(strict_types=1);

namespace App\Http\EventSubscriber;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\MetricsRecorder;
use App\Infrastructure\Runtime\OperationContextHolder;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class HttpAccessLogSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ChannelLoggerFactory $loggers,
        private RuntimeConfig $config,
        private OperationContextHolder $operationContext,
        private MetricsRecorder $metrics,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 4000],
            KernelEvents::RESPONSE => ['onResponse', -1000],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $event->getRequest()->attributes->set('_access_log_started_at', hrtime(true));
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $response = $event->getResponse();
        $context = $this->operationContext->get();

        if (null !== $context) {
            $response->headers->set('X-Request-ID', $context->requestId);
            $response->headers->set('X-Correlation-ID', $context->correlationId);
        }

        $status = $response->getStatusCode();
        $startedAt = $request->attributes->get('_access_log_started_at');
        $durationMs = \is_int($startedAt) ? round((hrtime(true) - $startedAt) / 1_000_000, 2) : null;
        $method = $request->getMethod();
        $metricMethod = \in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'], true) ? $method : 'OTHER';
        $route = $request->attributes->get('_route');
        $metricRoute = \is_string($route) ? $route : 'unmatched';
        if (null !== $durationMs) {
            $this->metrics->increment('app_http_requests_total', [$metricMethod, $metricRoute, (string) $status]);
            $this->metrics->observe('app_http_request_duration_seconds', $durationMs / 1000, [$metricMethod, $metricRoute]);
            if ($status >= 400) {
                $this->metrics->increment('app_http_errors_total', [$metricMethod, $metricRoute, (string) $status]);
            }
        }

        if ($status < 400 && $this->config->logSampleRate < 1.0) {
            $threshold = (int) round($this->config->logSampleRate * 1_000_000);
            if (0 === $threshold || random_int(1, 1_000_000) > $threshold) {
                return;
            }
        }

        $contextData = [
            'method' => $method,
            'path' => $request->getPathInfo(),
            'route' => $metricRoute,
            'status' => $status,
        ];
        if (null !== $durationMs) {
            $contextData['duration_ms'] = $durationMs;
        }

        try {
            $logger = $this->loggers->get('http');
            if ($status >= 500) {
                $logger->error('http.response', $contextData);
            } elseif ($status >= 400) {
                $logger->warning('http.response', $contextData);
            } else {
                $logger->info('http.response', $contextData);
            }
        } catch (\Throwable) {
            // Access logging must never break response delivery.
        }
    }
}
