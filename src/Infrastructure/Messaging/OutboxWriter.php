<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Infrastructure\Clock\Clock;
use App\Infrastructure\Observability\Tracing;
use App\Infrastructure\Runtime\OperationContextHolder;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Adds an outbox row using the caller's active MySQL transaction.
 */
final readonly class OutboxWriter
{
    public const SCHEMA_VERSION = 1;

    public function __construct(
        private Connection $connection,
        private MessagingConfig $queues,
        private OperationContextHolder $operationContext,
        private Tracing $tracing,
    ) {
    }

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $headers
     */
    public function enqueue(
        string $queueName,
        string $messageType,
        array $payload,
        array $headers = [],
        ?string $messageId = null,
        ?string $correlationId = null,
    ): string {
        $this->queues->queue($queueName);
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Outbox messages must be written inside the business MySQL transaction.');
        }

        $context = $this->operationContext->get();
        $messageId ??= Uuid::v7()->toRfc4122();
        $correlationId ??= (null !== $context ? $context->correlationId : null) ?? Uuid::v7()->toRfc4122();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        // Injection happens while the caller's span is active. The outbox publisher
        // extracts this stored context when it later creates its producer span.
        $headers = $this->tracing->inject($headers);
        $headers['message_id'] = $messageId;
        $headers['message_type'] = $messageType;
        $headers['schema_version'] = (string) self::SCHEMA_VERSION;
        $headers['correlation_id'] = $correlationId;
        if (null !== $context && '' !== $context->requestId) {
            $headers['request_id'] = $context->requestId;
        }

        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headersJson = json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->connection->insert('outbox_messages', [
            'message_id' => $messageId,
            'queue_name' => $queueName,
            'message_type' => $messageType,
            'payload' => $payloadJson,
            'headers' => $headersJson,
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => Clock::toDatabase($now),
            'created_at' => Clock::toDatabase($now),
        ]);

        return $messageId;
    }

    /**
     * Replays a dead-lettered message with its original message_id. If the original
     * outbox row still exists it is reset to pending instead of violating the unique key.
     *
     * @param array<string, mixed>  $payload
     * @param array<string, string> $headers
     */
    public function enqueueReplay(
        string $messageId,
        string $correlationId,
        string $queueName,
        string $messageType,
        array $payload,
        array $headers,
    ): void {
        $this->queues->queue($queueName);
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Outbox replay must be written inside the operator transaction.');
        }

        $headers = $this->tracing->inject($headers);
        $headers['message_id'] = $messageId;
        $headers['message_type'] = $messageType;
        $headers['schema_version'] = (string) self::SCHEMA_VERSION;
        $headers['correlation_id'] = $correlationId;
        unset($headers['attempt'], $headers['pool'], $headers['dlq_event_id'], $headers['dlq_failure_class'], $headers['dlq_error']);
        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headersJson = json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $nowDb = Clock::toDatabase(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        $this->connection->executeStatement(
            "INSERT INTO outbox_messages
                (message_id, queue_name, message_type, payload, headers, status, attempts, available_at, created_at)
             VALUES (?, ?, ?, ?, ?, 'pending', 0, ?, ?) AS new
             ON DUPLICATE KEY UPDATE
                queue_name = new.queue_name, message_type = new.message_type,
                payload = new.payload, headers = new.headers, status = 'pending', attempts = 0,
                available_at = new.available_at, published_at = NULL, last_error = NULL,
                locked_at = NULL, locked_until = NULL, locked_by = NULL",
            [$messageId, $queueName, $messageType, $payloadJson, $headersJson, $nowDb, $nowDb],
        );
    }
}
