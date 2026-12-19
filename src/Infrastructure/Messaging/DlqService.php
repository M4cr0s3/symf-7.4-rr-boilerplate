<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Infrastructure\Clock\Clock;
use App\Infrastructure\Database\DlqRecord;
use App\Infrastructure\Database\DlqRepository;
use App\Infrastructure\Observability\CriticalAlertNotifier;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class DlqService
{
    public function __construct(
        private Connection $connection,
        private DlqRepository $dlq,
        private OutboxWriter $outbox,
        private Clock $clock,
        private CriticalAlertNotifier $alerts,
    ) {
    }

    public function retry(string $messageId, string $actor): DlqRecord
    {
        $record = $this->connection->transactional(function (Connection $connection) use ($messageId, $actor): DlqRecord {
            $row = $connection->fetchAssociative(
                'SELECT * FROM dead_letter_messages WHERE message_id = ? FOR UPDATE',
                [$messageId],
            );
            if (!\is_array($row)) {
                throw new \RuntimeException(\sprintf('DLQ message %s was not found.', $messageId));
            }
            $record = DlqRecord::fromRow($row);
            if ('dead' !== $record->status) {
                throw new \RuntimeException(\sprintf('DLQ message %s is already replayed or being replayed.', $messageId));
            }
            if (!\is_array($record->envelope['payload'] ?? null) || true === ($record->envelope['malformed'] ?? false)) {
                throw new \RuntimeException('Malformed DLQ payload cannot be replayed automatically; inspect it with show and republish explicitly.');
            }

            $now = $this->clock->now();
            $headers = $record->headers;
            unset($headers['attempt'], $headers['pool'], $headers['dlq_event_id'], $headers['dlq_failure_class'], $headers['dlq_error'], $headers['dlq_original_queue'], $headers['dlq_attempts']);
            $this->outbox->enqueueReplay(
                messageId: $record->messageId,
                correlationId: $record->correlationId ?? Uuid::v4()->toRfc4122(),
                queueName: $record->queueName,
                messageType: $record->messageType,
                payload: $record->envelope['payload'],
                headers: $headers,
            );
            $connection->executeStatement(
                "UPDATE dead_letter_messages SET status = 'replayed', replayed_at = ?, updated_at = ? WHERE message_id = ?",
                [Clock::toDatabase($now), Clock::toDatabase($now), $messageId],
            );
            $this->dlq->audit('dlq.retry', $messageId, $record->queueName, $actor, [
                'original_attempts' => $record->attempts,
                'dead_letter_count' => $record->deadLetterCount,
            ], $now);

            return $record;
        });
        $this->resolveIfDrained($record->queueName);

        return $record;
    }

    /**
     * @return array{retried: int, failed: array<string, string>, requested: int}
     */
    public function retryAll(string $queue, int $limit, string $actor): array
    {
        $ids = $this->dlq->deadMessageIds($queue, $limit);
        $retried = 0;
        $failed = [];
        foreach ($ids as $id) {
            try {
                $this->retry($id, $actor);
                ++$retried;
            } catch (\Throwable $exception) {
                $failed[$id] = $exception->getMessage();
            }
        }

        $this->connection->transactional(function (Connection $connection) use ($queue, $actor, $limit, $retried, $failed): void {
            $now = $this->clock->now();
            $this->dlq->audit('dlq.retry_all', null, $queue, $actor, [
                'limit' => $limit,
                'retried' => $retried,
                'failed' => \count($failed),
            ], $now);
        });

        return ['retried' => $retried, 'failed' => $failed, 'requested' => \count($ids)];
    }

    public function purge(string $messageId, string $actor): DlqRecord
    {
        $record = $this->connection->transactional(function (Connection $connection) use ($messageId, $actor): DlqRecord {
            $row = $connection->fetchAssociative(
                'SELECT * FROM dead_letter_messages WHERE message_id = ? FOR UPDATE',
                [$messageId],
            );
            if (!\is_array($row)) {
                throw new \RuntimeException(\sprintf('DLQ message %s was not found.', $messageId));
            }
            $record = DlqRecord::fromRow($row);
            $connection->delete('dead_letter_messages', ['message_id' => $messageId]);
            $this->dlq->audit('dlq.purge', $messageId, $record->queueName, $actor, [
                'message_type' => $record->messageType,
                'status' => $record->status,
                'dead_letter_count' => $record->deadLetterCount,
            ], $this->clock->now());

            return $record;
        });
        $this->resolveIfDrained($record->queueName);

        return $record;
    }

    private function resolveIfDrained(string $queue): void
    {
        try {
            if (0 === $this->dlq->countDeadByQueue($queue)) {
                $this->alerts->resolveDlq($queue);
            }
        } catch (\Throwable) {
            // Notification recovery is best effort and never changes an operator command result.
        }
    }
}
