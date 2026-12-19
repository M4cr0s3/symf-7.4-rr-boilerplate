<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use App\Infrastructure\Clock\Clock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class OutboxRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Recovers expired leases. Exhausted records go to failed; others become claimable again.
     *
     * @return array{requeued: int, failed: int}
     */
    public function recoverExpiredLeases(\DateTimeImmutable $now, int $maxAttempts): array
    {
        $nowDb = Clock::toDatabase($now);
        $failed = $this->connection->executeStatement(
            "UPDATE outbox_messages
             SET status = 'failed', last_error = COALESCE(last_error, 'lease expired after maximum attempts'),
                 locked_at = NULL, locked_until = NULL, locked_by = NULL
             WHERE status = 'processing' AND locked_until < ? AND attempts >= ?",
            [$nowDb, $maxAttempts],
            [ParameterType::STRING, ParameterType::INTEGER],
        );
        $requeued = $this->connection->executeStatement(
            "UPDATE outbox_messages
             SET status = 'pending', available_at = ?, locked_at = NULL, locked_until = NULL, locked_by = NULL
             WHERE status = 'processing' AND locked_until < ? AND attempts < ?",
            [$nowDb, $nowDb, $maxAttempts],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
        );

        return ['requeued' => $requeued, 'failed' => $failed];
    }

    /**
     * Reserves a batch in a short MySQL transaction with SKIP LOCKED.
     *
     * @return list<OutboxRecord>
     */
    public function claimBatch(int $limit, string $owner, int $leaseSeconds, \DateTimeImmutable $now): array
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Outbox claim requires its own short transaction.');
        }

        $lockedUntil = $now->modify(\sprintf('+%d seconds', $leaseSeconds));
        $nowDb = Clock::toDatabase($now);

        $this->connection->beginTransaction();
        try {
            $rows = $this->connection->fetchAllAssociative(
                "SELECT * FROM outbox_messages
                 WHERE status = 'pending' AND available_at <= ?
                 ORDER BY id ASC
                 LIMIT ?
                 FOR UPDATE SKIP LOCKED",
                [$nowDb, $limit],
                [ParameterType::STRING, ParameterType::INTEGER],
            );

            if ([] === $rows) {
                $this->connection->commit();

                return [];
            }

            $placeholders = [];
            $params = [
                'now' => $nowDb,
                'until' => Clock::toDatabase($lockedUntil),
                'owner' => $owner,
            ];
            $types = [
                'now' => ParameterType::STRING,
                'until' => ParameterType::STRING,
                'owner' => ParameterType::STRING,
            ];
            foreach ($rows as $index => $row) {
                $key = 'id'.$index;
                $placeholders[] = ':'.$key;
                $params[$key] = (int) $row['id'];
                $types[$key] = ParameterType::INTEGER;
            }

            $this->connection->executeStatement(
                "UPDATE outbox_messages
                 SET status = 'processing', locked_at = :now, locked_until = :until,
                     locked_by = :owner, attempts = attempts + 1
                 WHERE id IN (".implode(', ', $placeholders).')',
                $params,
                $types,
            );
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        $records = [];
        foreach ($rows as $row) {
            $row['status'] = 'processing';
            $row['attempts'] = (int) $row['attempts'] + 1;
            $row['locked_at'] = $nowDb;
            $row['locked_until'] = Clock::toDatabase($lockedUntil);
            $row['locked_by'] = $owner;
            $records[] = OutboxRecord::fromRow($row);
        }

        return $records;
    }

    public function markPublished(int $id, string $owner, \DateTimeImmutable $now): bool
    {
        return 1 === $this->connection->executeStatement(
            "UPDATE outbox_messages
             SET status = 'published', published_at = ?, locked_at = NULL, locked_until = NULL,
                 locked_by = NULL, last_error = NULL
             WHERE id = ? AND status = 'processing' AND locked_by = ?",
            [Clock::toDatabase($now), $id, $owner],
            [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        );
    }

    /**
     * @return bool true when the terminal failed status was reached
     */
    public function markFailedAttempt(OutboxRecord $record, string $owner, string $error, int $maxAttempts, \DateTimeImmutable $now, int $baseMs, int $maxMs): bool
    {
        $error = mb_substr($error, 0, 8000);
        $terminal = $record->attempts >= $maxAttempts;

        if ($terminal) {
            $updated = $this->connection->executeStatement(
                "UPDATE outbox_messages
                 SET status = 'failed', last_error = ?, locked_at = NULL, locked_until = NULL, locked_by = NULL
                 WHERE id = ? AND status = 'processing' AND locked_by = ?",
                [$error, $record->id, $owner],
                [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
            );

            return 1 === $updated;
        }

        $exponent = min(20, max(0, $record->attempts - 1));
        $base = min($maxMs, $baseMs * (2 ** $exponent));
        $delayMs = (int) round($base * (random_int(80, 120) / 100));
        $availableAt = $now->modify(\sprintf('+%d milliseconds', $delayMs));
        $this->connection->executeStatement(
            "UPDATE outbox_messages
             SET status = 'pending', available_at = ?, last_error = ?,
                 locked_at = NULL, locked_until = NULL, locked_by = NULL
             WHERE id = ? AND status = 'processing' AND locked_by = ?",
            [Clock::toDatabase($availableAt), $error, $record->id, $owner],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        );

        return false;
    }
}
