<?php

declare(strict_types=1);

namespace App\Http\EventSubscriber;

use App\Http\Exception\ApiProblemException;
use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class CorsSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private RuntimeConfig $config,
        private ChannelLoggerFactory $loggers,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 8000],
            KernelEvents::RESPONSE => ['onResponse', -500],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $origin = $request->headers->get('Origin');
        if (null === $origin) {
            return;
        }

        $allowedOrigin = $this->allowedOrigin($origin);
        $isPreflight = $request->isMethod('OPTIONS') && $request->headers->has('Access-Control-Request-Method');

        if (null === $allowedOrigin) {
            if ($isPreflight) {
                $this->deny('security.cors_origin_denied', $request->getPathInfo());
            }

            return;
        }

        if (!$isPreflight) {
            $request->attributes->set('_cors_allowed_origin', $allowedOrigin);

            return;
        }

        $requestedMethod = strtoupper((string) $request->headers->get('Access-Control-Request-Method'));
        if (!\in_array($requestedMethod, $this->config->corsAllowedMethods, true)) {
            $this->deny('security.cors_method_denied', $request->getPathInfo());
        }

        $requestedHeaders = $this->requestedHeaders((string) $request->headers->get('Access-Control-Request-Headers', ''));
        foreach ($requestedHeaders as $header) {
            if (!\in_array(strtolower($header), $this->config->corsAllowedHeaders, true)) {
                $this->deny('security.cors_header_denied', $request->getPathInfo());
            }
        }

        $response = new Response(status: 204);
        $response->headers->set('Access-Control-Allow-Origin', $allowedOrigin);
        $response->headers->set('Access-Control-Allow-Methods', implode(', ', $this->config->corsAllowedMethods));
        $response->headers->set(
            'Access-Control-Allow-Headers',
            [] === $requestedHeaders ? implode(', ', $this->config->corsAllowedHeaders) : implode(', ', $requestedHeaders),
        );
        $response->headers->set('Access-Control-Max-Age', (string) $this->config->corsMaxAge);
        $response->setVary(['Origin', 'Access-Control-Request-Method', 'Access-Control-Request-Headers'], false);
        $event->setResponse($response);
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $origin = $event->getRequest()->attributes->get('_cors_allowed_origin');
        if (!\is_string($origin)) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Access-Control-Expose-Headers', 'X-Request-ID, X-Correlation-ID');
        $response->setVary(['Origin'], false);
    }

    private function allowedOrigin(string $origin): ?string
    {
        foreach ($this->config->corsAllowedOrigins as $allowed) {
            if ('*' === $allowed) {
                return '*';
            }
            if (0 === strcasecmp(rtrim($allowed, '/'), rtrim($origin, '/'))) {
                return $origin;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function requestedHeaders(string $header): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $header)),
            static fn (string $value): bool => '' !== $value,
        ));
    }

    private function deny(string $event, string $path): never
    {
        try {
            $this->loggers->get('security')->warning($event, ['path' => $path]);
        } catch (\Throwable) {
        }

        throw new ApiProblemException(403, 'CORS_FORBIDDEN', 'Origin, method or headers are not allowed by CORS.');
    }
}
