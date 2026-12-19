<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use App\Domain\Message\MessageEnvelope;
use App\Infrastructure\Clock\Clock;

final readonly class OutboxRecord
{
    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $id,
        public string $messageId,
        public string $queueName,
        public string $messageType,
        public array $payload,
        public array $headers,
        public int $attempts,
        public string $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $payload = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
        $headers = json_decode((string) $row['headers'], true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($payload) || !\is_array($headers)) {
            throw new \UnexpectedValueException('Outbox JSON columns contain an unexpected type.');
        }

        $normalizedHeaders = [];
        foreach ($headers as $key => $value) {
            if (\is_string($key) && \is_string($value)) {
                $normalizedHeaders[$key] = $value;
            }
        }
        $correlationId = $normalizedHeaders['correlation_id'] ?? '';

        return new self(
            id: (int) $row['id'],
            messageId: (string) $row['message_id'],
            queueName: (string) $row['queue_name'],
            messageType: (string) $row['message_type'],
            payload: $payload,
            headers: $normalizedHeaders + ('' === $correlationId ? [] : ['correlation_id' => $correlationId]),
            attempts: (int) $row['attempts'],
            createdAt: (string) $row['created_at'],
        );
    }

    public function correlationId(): string
    {
        return $this->headers['correlation_id'] ?? $this->messageId;
    }

    public function toEnvelope(): MessageEnvelope
    {
        $headers = $this->headers;
        $headers['attempt'] = '1';

        return new MessageEnvelope(
            messageId: $this->messageId,
            messageType: $this->messageType,
            schemaVersion: 1,
            correlationId: $this->correlationId(),
            createdAt: Clock::fromDatabase($this->createdAt)->format(\DateTimeInterface::ATOM),
            payload: $this->payload,
            headers: $headers,
        );
    }
}
