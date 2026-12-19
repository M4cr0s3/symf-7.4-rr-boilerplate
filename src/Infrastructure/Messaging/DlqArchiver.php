<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Domain\Message\MessageEnvelope;
use App\Infrastructure\Database\DlqRepository;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\CriticalAlertNotifier;
use Doctrine\DBAL\Connection;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Consumes terminal transport DLQs and indexes every original message in MySQL.
 * Operator commands work against this durable registry.
 */
final readonly class DlqArchiver
{
    public function __construct(
        private Connection $connection,
        private DlqRepository $dlq,
        private ChannelLoggerFactory $loggers,
        private CriticalAlertNotifier $alerts,
    ) {
    }

    public function archive(ReceivedTaskInterface $task): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $raw = $task->getPayload();
        $headers = $this->flattenHeaders($task->getHeaders());
        $envelope = null;
        try {
            $envelope = MessageEnvelope::fromJson($raw);
        } catch (\Throwable) {
            // Malformed payloads are still archived for inspection and cannot be replayed automatically.
        }

        $taskMessageId = $task->getId();
        $messageId = null !== $envelope ? $envelope->messageId : (MessageEnvelope::isUuid($taskMessageId)
            ? $taskMessageId
            : Uuid::v5(Uuid::fromString('00000000-0000-0000-0000-000000000000'), $raw)->toRfc4122());
        $eventId = $headers['dlq_event_id'] ?? Uuid::v4()->toRfc4122();
        $queueName = $headers['dlq_original_queue'] ?? preg_replace('/\.dlq$/', '', $task->getQueue());
        $messageType = null !== $envelope ? $envelope->messageType : ($headers['message_type'] ?? 'unknown.message');
        $correlation = null !== $envelope ? $envelope->correlationId : ($headers['correlation_id'] ?? null);
        if (null !== $correlation && !MessageEnvelope::isUuid($correlation)) {
            $correlation = null;
        }

        if (null !== $envelope) {
            $envelopeJson = $envelope->toJson();
            $storedHeaders = $envelope->headers;
            $attempts = $envelope->attempt();
            $schemaVersion = $envelope->schemaVersion;
        } else {
            $envelopeJson = json_encode([
                'message_id' => $messageId,
                'message_type' => mb_substr($messageType, 0, 191),
                'schema_version' => (int) ($headers['schema_version'] ?? 0),
                'correlation_id' => $correlation,
                'created_at' => $headers['created_at'] ?? $now->format(\DateTimeInterface::ATOM),
                'payload' => ['raw_payload_base64' => base64_encode($raw)],
                'headers' => $headers,
                'malformed' => true,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $storedHeaders = $headers;
            $attempts = (int) ($headers['dlq_attempts'] ?? 1);
            $schemaVersion = (int) ($headers['schema_version'] ?? 0);
        }

        $fields = [
            'message_id' => $messageId,
            'queue_name' => mb_substr($queueName, 0, 191),
            'message_type' => mb_substr($messageType, 0, 191),
            'schema_version' => max(0, $schemaVersion),
            'correlation_id' => $correlation,
            'envelope' => $envelopeJson,
            'headers' => json_encode($storedHeaders, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'attempts' => max(1, $attempts),
            'failure_class' => mb_substr($headers['dlq_failure_class'] ?? 'unknown', 0, 32),
            'error' => isset($headers['dlq_error']) ? mb_substr($headers['dlq_error'], 0, 8000) : null,
        ];

        $this->connection->beginTransaction();
        try {
            $changed = $this->dlq->archive($fields, $eventId, $now);
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        if ($changed) {
            $this->loggers->get('jobs')->warning('jobs.dead_letter_archived', [
                'original_queue' => $fields['queue_name'],
                'message_type' => $fields['message_type'],
                'failure_class' => $fields['failure_class'],
                'attempts' => $fields['attempts'],
            ]);
            $this->alerts->recordDlqGrowth($fields['queue_name']);
        }
    }

    /**
     * @param array<string, array<int, string>> $headers
     *
     * @return array<string, string>
     */
    private function flattenHeaders(array $headers): array
    {
        $flat = [];
        foreach ($headers as $name => $values) {
            $flat[strtolower((string) $name)] = implode(', ', array_map('strval', $values));
        }

        return $flat;
    }
}
