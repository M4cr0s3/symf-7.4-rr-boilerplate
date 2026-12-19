<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Database\DlqRepository;
use App\Infrastructure\Messaging\DlqArchiver;
use App\Infrastructure\Messaging\DlqService;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\MessageEnvelopeFactory;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;
use Symfony\Component\Uid\Uuid;

final class DlqFlowTest extends IntegrationTestCase
{
    public function testArchiveIsIdempotentAndReplayPreservesMessageId(): void
    {
        $envelope = MessageEnvelopeFactory::make('test.unknown_type', [], [
            'traceparent' => '00-4bd7bfa1601a4ac2f4419ffbb54ca702-77203533450f78b3-01',
        ]);
        $eventId = Uuid::v4()->toRfc4122();
        $task = $this->dlqTask($envelope->toJson(), $envelope->messageId, $eventId);

        $archiver = static::getContainer()->get(DlqArchiver::class);
        self::assertInstanceOf(DlqArchiver::class, $archiver);
        $archiver->archive($task);
        $archiver->archive($task);

        $repository = new DlqRepository($this->db);
        $record = $repository->find($envelope->messageId);
        self::assertNotNull($record);
        self::assertSame('app.processing', $record->queueName);
        self::assertSame('permanent', $record->failureClass);
        self::assertSame(1, $record->deadLetterCount, 'The same DLQ event must not inflate death count on redelivery.');
        self::assertSame('dead', $record->status);
        self::assertSame([], $record->payload());
        self::assertSame('00-4bd7bfa1601a4ac2f4419ffbb54ca702-77203533450f78b3-01', $record->headers['traceparent'] ?? null);

        // A second, genuinely new DLQ event for the same original message increments the counter.
        $archiver->archive($this->dlqTask($envelope->toJson(), $envelope->messageId, Uuid::v4()->toRfc4122()));
        self::assertSame(2, $repository->find($envelope->messageId)?->deadLetterCount);

        $service = static::getContainer()->get(DlqService::class);
        self::assertInstanceOf(DlqService::class, $service);
        $replayed = $service->retry($envelope->messageId, 'phpunit-operator');
        self::assertSame($envelope->messageId, $replayed->messageId);

        $outboxRow = $this->db->fetchAssociative('SELECT * FROM outbox_messages WHERE message_id = ?', [$envelope->messageId]);
        self::assertIsArray($outboxRow);
        self::assertSame('pending', $outboxRow['status']);
        self::assertSame('test.unknown_type', $outboxRow['message_type']);
        self::assertSame(2, (int) $this->db->fetchOne("SELECT SUM(dead_letter_count) FROM dead_letter_messages WHERE status = 'replayed'"));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM operator_audit_log WHERE action = 'dlq.retry' AND message_id = ? AND actor = 'phpunit-operator'", [$envelope->messageId]));

        // Replay reuses the existing outbox row rather than violating unique(message_id).
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already replayed');
        $service->retry($envelope->messageId, 'must-not-be-allowed');
    }

    private function dlqTask(string $payload, string $messageId, string $eventId): ReceivedTaskInterface
    {
        $task = $this->createMock(ReceivedTaskInterface::class);
        $task->method('getPayload')->willReturn($payload);
        $task->method('getId')->willReturn($messageId);
        $task->method('getQueue')->willReturn('app.processing.dlq');
        $task->method('getPipeline')->willReturn('app.processing.dlq');
        $task->method('getName')->willReturn('test.unknown_type');
        $task->method('getHeaders')->willReturn([
            'dlq_event_id' => [$eventId],
            'dlq_original_queue' => ['app.processing'],
            'dlq_failure_class' => ['permanent'],
            'dlq_error' => ['No handler is registered for message type "test.unknown_type".'],
            'dlq_attempts' => ['1'],
        ]);

        return $task;
    }
}
