<?php

declare(strict_types=1);

namespace App\Http\EventSubscriber;

use App\Http\Exception\ApiProblemException;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces that internal management routes are unreachable through the public worker,
 * even if someone publishes the internal port by mistake.
 */
final readonly class RouteScopeSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ChannelLoggerFactory $loggers,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 15000]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $role = $_SERVER['APP_ROLE'] ?? 'cli';
        $path = $event->getRequest()->getPathInfo();
        $isManagementRoute = str_starts_with($path, '/internal/') || '/metrics' === $path;
        $blocked = ('http' === $role && $isManagementRoute)
            || ('management' === $role && !$isManagementRoute)
            || ('management' === $role && '/metrics' === $path && 'outbox' !== ($_SERVER['APP_MAIN_ROLE'] ?? 'http'));

        if (!$blocked) {
            return;
        }

        if ('http' === $role && $isManagementRoute) {
            try {
                $this->loggers->get('security')->warning('security.internal_route_blocked', [
                    'path' => $path,
                    'method' => $event->getRequest()->getMethod(),
                ]);
            } catch (\Throwable) {
                // The access decision does not depend on logging availability.
            }
        }

        throw new ApiProblemException(404, 'NOT_FOUND', 'Resource not found.');
    }
}
