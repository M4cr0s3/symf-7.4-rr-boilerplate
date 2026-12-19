<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\Tracing;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;

final readonly class QueryInstrumentationMiddleware implements Middleware
{
    public function __construct(
        private Tracing $tracing,
        private ChannelLoggerFactory $loggers,
        private RuntimeConfig $config,
    ) {
    }

    public function wrap(Driver $driver): Driver
    {
        return new QueryInstrumentedDriver(
            $driver,
            new QueryObserver($this->tracing, $this->loggers, $this->config),
        );
    }
}
