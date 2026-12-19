<?php

declare(strict_types=1);

namespace App\Infrastructure\Observability;

use App\Infrastructure\Config\RuntimeConfig;
use Spiral\Goridge\RPC\RPC;
use Spiral\RoadRunner\Metrics\Metrics;

/**
 * Sends application metrics to the RoadRunner metrics plugin over its local RPC.
 * Metric failures are best effort and never affect request or job outcomes.
 */
final class MetricsRecorder
{
    private readonly ?Metrics $metrics;

    public function __construct()
    {
        if (RuntimeConfig::envBool('METRICS_ENABLED', false)) {
            $this->metrics = new Metrics(RPC::create(
                RuntimeConfig::envString('METRICS_RPC_ADDRESS', 'tcp://127.0.0.1:6001'),
            ));
        } else {
            $this->metrics = null;
        }
    }

    /**
     * @param list<string|int> $labels
     */
    public function increment(string $name, array $labels = [], float $value = 1.0): void
    {
        if (null === $this->metrics) {
            return;
        }
        try {
            $this->metrics->add($name, $value, $labels);
        } catch (\Throwable) {
        }
    }

    /**
     * @param list<string|int> $labels
     */
    public function observe(string $name, float $value, array $labels = []): void
    {
        if (null === $this->metrics) {
            return;
        }
        try {
            $this->metrics->observe($name, $value, $labels);
        } catch (\Throwable) {
        }
    }
}
