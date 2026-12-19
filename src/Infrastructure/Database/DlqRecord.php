<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

final readonly class DlqRecord
{
    /**
     * @param array<string, mixed> $envelope
     * @param array<string, mixed> $headers
     */
    public function __construct(
        public int $id,
        public string $messageId,
        public string $queueName,
        public string $messageType,
        public int $schemaVersion,
        public ?string $correlationId,
        public array $envelope,
        public array $headers,
        public int $attempts,
        public string $failureClass,
        public ?string $error,
        public string $firstDeadAt,
        public string $lastDeadAt,
        public int $deadLetterCount,
        public string $status,
        public ?string $replayedAt,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $envelope = json_decode((string) $row['envelope'], true, 512, JSON_THROW_ON_ERROR);
        $headers = json_decode((string) $row['headers'], true, 512, JSON_THROW_ON_ERROR);

        return new self(
            id: (int) $row['id'],
            messageId: (string) $row['message_id'],
            queueName: (string) $row['queue_name'],
            messageType: (string) $row['message_type'],
            schemaVersion: (int) $row['schema_version'],
            correlationId: \is_string($row['correlation_id'] ?? null) ? $row['correlation_id'] : null,
            envelope: \is_array($envelope) ? $envelope : [],
            headers: \is_array($headers) ? $headers : [],
            attempts: (int) $row['attempts'],
            failureClass: (string) $row['failure_class'],
            error: \is_string($row['error'] ?? null) ? $row['error'] : null,
            firstDeadAt: (string) $row['first_dead_at'],
            lastDeadAt: (string) $row['last_dead_at'],
            deadLetterCount: (int) $row['dead_letter_count'],
            status: (string) $row['status'],
            replayedAt: \is_string($row['replayed_at'] ?? null) ? $row['replayed_at'] : null,
            createdAt: (string) $row['created_at'],
            updatedAt: (string) $row['updated_at'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $payload = $this->envelope['payload'] ?? null;

        return \is_array($payload) ? $payload : [];
    }
}
