<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Domain\Exception\PermanentException;
use App\Domain\Message\MessageEnvelope;
use App\Infrastructure\Clock\Clock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Commits business changes and the processed_messages marker in one MySQL transaction.
 */
final readonly class JobExecutor
{
    public function __construct(
        private Connection $connection,
        private HandlerRegistry $handlers,
        private ErrorClassifier $classifier,
        private Clock $clock,
    ) {
    }

    public function execute(MessageEnvelope $envelope): JobExecutionResult
    {
        $handler = $this->handlers->find($envelope->messageType);
        if (null === $handler) {
            return JobExecutionResult::failure(
                ErrorCategory::Permanent,
                new PermanentException(\sprintf('No handler is registered for message type "%s".', $envelope->messageType)),
            );
        }

        $handlerName = $handler::class;
        if ($this->isProcessed($envelope->messageId, $handlerName)) {
            return JobExecutionResult::success(true);
        }

        $this->connection->beginTransaction();
        try {
            $handler->handle($envelope);
            $this->connection->insert('processed_messages', [
                'message_id' => $envelope->messageId,
                'handler' => $handlerName,
                'processed_at' => Clock::toDatabase($this->clock->now()),
            ]);
            $this->connection->commit();

            return JobExecutionResult::success();
        } catch (\Throwable $error) {
            try {
                if ($this->connection->isTransactionActive()) {
                    $this->connection->rollBack();
                }
            } catch (\Throwable) {
                // Preserve the original handler error for classification.
            }

            if ($error instanceof UniqueConstraintViolationException && $this->isProcessed($envelope->messageId, $handlerName)) {
                return JobExecutionResult::success(true);
            }

            return JobExecutionResult::failure($this->classifier->classify($error), $error);
        }
    }

    private function isProcessed(string $messageId, string $handlerName): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM processed_messages WHERE message_id = ? AND handler = ?',
            [$messageId, $handlerName],
        );
    }
}
