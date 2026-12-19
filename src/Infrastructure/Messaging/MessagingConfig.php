<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class MessagingConfig
{
    public const EXCHANGE = 'app.events';

    /** @var array<string, QueueDefinition> */
    private array $queues = [];

    public function __construct(string $configPath)
    {
        try {
            $data = Yaml::parseFile($configPath);
        } catch (ParseException $exception) {
            throw new \InvalidArgumentException('Messaging configuration is not valid YAML.', 0, $exception);
        }
        if (!\is_array($data) || !\is_array($data['queues'] ?? null) || !\is_array($data['defaults'] ?? null)) {
            throw new \InvalidArgumentException('Messaging configuration must contain defaults and queues maps.');
        }

        $defaults = $data['defaults'];
        foreach ($data['queues'] as $name => $overrides) {
            if (!\is_string($name) || '' === $name || !\is_array($overrides)) {
                throw new \InvalidArgumentException('Each messaging queue must have a non-empty string name.');
            }
            $settings = array_replace($defaults, $overrides);
            $delays = $settings['retry_delays_seconds'] ?? null;
            if (!\is_array($delays) || [] === $delays) {
                throw new \InvalidArgumentException("Queue {$name} must define at least one retry delay.");
            }
            $retryDelays = [];
            foreach ($delays as $delay) {
                if (!\is_int($delay) || $delay < 1) {
                    throw new \InvalidArgumentException("Queue {$name} retry delays must be positive integers.");
                }
                $retryDelays[] = $delay;
            }
            $jitter = $settings['jitter_ratio'] ?? 0.0;
            if (!\is_numeric($jitter) || (float) $jitter < 0.0 || (float) $jitter > 1.0) {
                throw new \InvalidArgumentException("Queue {$name} jitter ratio must be between 0 and 1.");
            }

            $definition = new QueueDefinition(
                name: $name,
                prefetch: $this->positiveInt($name, $settings, 'prefetch'),
                maxAttempts: $this->positiveInt($name, $settings, 'max_attempts'),
                retryDelaysSeconds: array_values(array_unique($retryDelays)),
                jitterRatio: (float) $jitter,
                jobTimeoutSeconds: $this->positiveInt($name, $settings, 'job_timeout_seconds'),
                idempotencyRetentionDays: $this->positiveInt($name, $settings, 'idempotency_retention_days'),
            );
            $this->queues[$name] = $definition;
        }

        if ([] === $this->queues) {
            throw new \InvalidArgumentException('At least one messaging queue must be configured.');
        }
    }

    /**
     * @return array<string, QueueDefinition>
     */
    public function queues(): array
    {
        return $this->queues;
    }

    public function queue(string $name): QueueDefinition
    {
        return $this->queues[$name] ?? throw new \InvalidArgumentException(\sprintf('Unknown queue "%s".', $name));
    }

    /**
     * Retry lanes with fixed queue-level TTL. Jitter is expressed by choosing
     * between several bounded TTL lanes, avoiding per-message TTL head-of-line blocking.
     *
     * @return list<int> TTL values in seconds for one retry tier
     */
    public function retryLanes(QueueDefinition $queue, int $tier): array
    {
        $base = $queue->retryDelaysSeconds[min(max(0, $tier), \count($queue->retryDelaysSeconds) - 1)];
        $lanes = [$base];
        if ($queue->jitterRatio > 0.0) {
            $lanes[] = max(1, (int) round($base * (1.0 - $queue->jitterRatio)));
            $lanes[] = max(1, (int) round($base * (1.0 + $queue->jitterRatio)));
        }

        $lanes = array_values(array_unique($lanes));
        sort($lanes);

        return $lanes;
    }

    /**
     * @return list<int> All distinct TTL values used by a queue
     */
    public function allRetryTtls(QueueDefinition $queue): array
    {
        $ttls = [];
        foreach (array_keys($queue->retryDelaysSeconds) as $tier) {
            array_push($ttls, ...$this->retryLanes($queue, $tier));
        }
        $ttls = array_values(array_unique($ttls));
        sort($ttls);

        return $ttls;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function positiveInt(string $queue, array $settings, string $key): int
    {
        $value = $settings[$key] ?? null;
        if (!\is_int($value) || $value < 1) {
            throw new \InvalidArgumentException("Queue {$queue} setting {$key} must be a positive integer.");
        }

        return $value;
    }
}
