<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

final readonly class ChannelLoggerFactory
{
    public function __construct(private ContainerInterface $locator)
    {
    }

    public function get(string $channel): LoggerInterface
    {
        $logger = $this->locator->get($channel);
        if (!$logger instanceof LoggerInterface) {
            throw new \InvalidArgumentException(\sprintf('Monolog channel "%s" is not configured.', $channel));
        }

        return $logger;
    }
}
