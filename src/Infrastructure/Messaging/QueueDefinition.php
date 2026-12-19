<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

final readonly class QueueDefinition
{
    /**
     * @param list<int> $retryDelaysSeconds
     */
    public function __construct(
        public string $name,
        public int $prefetch,
        public int $maxAttempts,
        public array $retryDelaysSeconds,
        public float $jitterRatio,
        public int $jobTimeoutSeconds,
        public int $idempotencyRetentionDays,
    ) {
    }

    public function dlqName(): string
    {
        return $this->name.'.dlq';
    }

    public function poolName(): string
    {
        return 'work_'.preg_replace('/[^a-zA-Z0-9]+/', '_', $this->name);
    }

    public function dlqPoolName(): string
    {
        return 'dlq_'.preg_replace('/[^a-zA-Z0-9]+/', '_', $this->name);
    }

    /**
     * RoadRunner's configuration loader treats dots as nested paths. Keep the
     * configured pipeline identifiers dot-free while AMQP queue names and the
     * message-level pipeline metadata retain their public dotted names.
     */
    public function rrWorkPipelineName(): string
    {
        return 'queue_'.trim((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $this->name), '_');
    }

    public function rrDlqPipelineName(): string
    {
        return $this->rrWorkPipelineName().'_dlq';
    }
}
