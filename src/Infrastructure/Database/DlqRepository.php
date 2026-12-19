<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class DlqRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Idempotently stores a dead-letter delivery indexed by (message_id, dlq_event_id).
     * The caller owns the transaction.
     *
     * @param array<string, mixed> $fields
     *
     * @return bool true when this event changed the registry
     */
    public function archive(array $fields, string $eventId, \DateTimeImmutable $now): bool
    {
        $nowDb = $now->format('Y-m-d H:i:s.u');
        $existing = $this->connection->fetchAssociative(
            'SELECT id, last_dlq_event_id FROM dead_letter_messages WHERE message_id = ? FOR UPDATE',
            [$fields['message_id']],
        );

        if (\is_array($existing) && $existing['last_dlq_event_id'] === $eventId) {
            return false;
        }

        if (\is_array($existing)) {
            $this->connection->executeStatement(
                "UPDATE dead_letter_messages
                 SET queue_name = ?, message_type = ?, schema_version = ?, correlation_id = ?,
                     envelope = ?, headers = ?, attempts = ?, failure_class = ?, error = ?,
                     last_dead_at = ?, dead_letter_count = dead_letter_count + 1, status = 'dead',
                     replayed_at = NULL, last_dlq_event_id = ?, updated_at = ?
                 WHERE id = ?",
                [
                    $fields['queue_name'], $fields['message_type'], $fields['schema_version'], $fields['correlation_id'],
                    $fields['envelope'], $fields['headers'], $fields['attempts'], $fields['failure_class'], $fields['error'],
                    $nowDb, $eventId, $nowDb, (int) $existing['id'],
                ],
            );
        } else {
            $this->connection->executeStatement(
                "INSERT INTO dead_letter_messages
                    (message_id, queue_name, message_type, schema_version, correlation_id, envelope, headers,
                     attempts, failure_class, error, first_dead_at, last_dead_at, dead_letter_count, status,
                     replayed_at, last_dlq_event_id, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'dead', NULL, ?, ?, ?)",
                [
                    $fields['message_id'], $fields['queue_name'], $fields['message_type'], $fields['schema_version'],
                    $fields['correlation_id'], $fields['envelope'], $fields['headers'], $fields['attempts'],
                    $fields['failure_class'], $fields['error'], $nowDb, $nowDb, $eventId, $nowDb, $nowDb,
                ],
            );
        }

        return true;
    }

    public function find(string $messageId): ?DlqRecord
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM dead_letter_messages WHERE message_id = ?',
            [$messageId],
        );

        return \is_array($row) ? DlqRecord::fromRow($row) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listByQueue(string $queue, int $limit): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT message_id, queue_name, message_type, attempts, failure_class, last_dead_at, dead_letter_count, status
             FROM dead_letter_messages WHERE queue_name = ? ORDER BY last_dead_at DESC LIMIT ?',
            [$queue, $limit],
            [ParameterType::STRING, ParameterType::INTEGER],
        );
    }

    /**
     * @return list<string>
     */
    public function deadMessageIds(string $queue, int $limit): array
    {
        return $this->connection->fetchFirstColumn(
            "SELECT message_id FROM dead_letter_messages WHERE queue_name = ? AND status = 'dead'
             ORDER BY first_dead_at ASC LIMIT ?",
            [$queue, $limit],
            [ParameterType::STRING, ParameterType::INTEGER],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function stats(?string $queue = null): array
    {
        $sql = "SELECT queue_name, COUNT(*) AS total,
                    SUM(status = 'dead') AS dead,
                    SUM(status = 'replayed') AS replayed,
                    MAX(last_dead_at) AS last_dead_at
                FROM dead_letter_messages";
        $params = [];
        if (null !== $queue) {
            $sql .= ' WHERE queue_name = ?';
            $params[] = $queue;
        }
        $sql .= ' GROUP BY queue_name ORDER BY queue_name';

        return $this->connection->fetchAllAssociative($sql, $params);
    }

    /**
     * @param array<string, mixed> $details
     */
    public function audit(string $action, ?string $messageId, ?string $queue, string $actor, array $details, \DateTimeImmutable $now): void
    {
        $this->connection->insert('operator_audit_log', [
            'action' => $action,
            'message_id' => $messageId,
            'queue_name' => $queue,
            'actor' => mb_substr($actor, 0, 128),
            'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function countDeadByQueue(string $queue): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM dead_letter_messages WHERE queue_name = ? AND status = 'dead'",
            [$queue],
        );
    }
}
