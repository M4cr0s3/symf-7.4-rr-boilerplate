<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Exception\PermanentException;
use App\Domain\Exception\TemporaryException;
use App\Domain\Message\MessageEnvelope;
use App\Infrastructure\Clock\Clock;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Logging\SensitiveDataRedactor;
use App\Infrastructure\Messaging\DlqArchiver;
use App\Infrastructure\Messaging\ErrorClassifier;
use App\Infrastructure\Messaging\HandlerRegistry;
use App\Infrastructure\Messaging\JobExecutor;
use App\Infrastructure\Messaging\JobWorker;
use App\Infrastructure\Messaging\MessagingConfig;
use App\Infrastructure\Messaging\RabbitTopology;
use App\Infrastructure\Messaging\ReliablePublisher;
use App\Infrastructure\Observability\MetricsRecorder;
use App\Infrastructure\Observability\SentryReporter;
use App\Infrastructure\Observability\Tracing;
use App\Infrastructure\Runtime\OperationRuntime;
use App\Tests\Support\FakeReceivedTask;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\MessageEnvelopeFactory;
use App\Tests\Support\ScriptedHandler;

final class JobWorkerTest extends IntegrationTestCase
{
    public function testSuccessfulAndDuplicateDeliveriesAckOnlyAfterCommittedIdempotency(): void
    {
        $handler = new ScriptedHandler('test.success', null, function (): void {
            $this->db->insert('examples', [
                'id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2401',
                'name' => 'job success',
                'description' => null,
                'status' => 'processed',
                'created_at' => '2026-12-19 12:00:00.000000',
                'processed_at' => '2026-12-19 12:00:01.000000',
            ]);
        });
        $worker = $this->worker($handler);
        $envelope = MessageEnvelopeFactory::make('test.success');

        $committedBeforeAck = false;
        $first = FakeReceivedTask::fromEnvelope($envelope, 'app.processing', function () use (&$committedBeforeAck): void {
            $committedBeforeAck = 1 === (int) $this->db->fetchOne('SELECT COUNT(*) FROM processed_messages')
                && 1 === (int) $this->db->fetchOne('SELECT COUNT(*) FROM examples');
        });
        $worker->process($first);

        self::assertTrue($committedBeforeAck, 'Transport ACK must happen after business data and idempotency marker are committed.');
        self::assertSame(1, $handler->calls);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM processed_messages'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM examples'));

        $second = FakeReceivedTask::fromEnvelope($envelope);
        $worker->process($second);
        self::assertSame(1, $first->ackCount);
        self::assertSame(1, $second->ackCount);
        self::assertSame(1, $handler->calls, 'Redelivery must not execute the handler a second time.');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM processed_messages'));
        $queues = static::getContainer()->get(MessagingConfig::class);
        foreach ($queues->allRetryTtls($queues->queue('app.processing')) as $ttl) {
            self::assertSame(0, $this->rabbit->count(RabbitTopology::retryQueueName('app.processing', $ttl)));
        }
        self::assertSame(0, $this->rabbit->count('app.processing.dlq'));
    }

    public function testTemporaryFailureIsAckedAfterDelayedRetryPublishAndReturnsViaDlx(): void
    {
        $handler = new ScriptedHandler('test.temporary', new TemporaryException('temporary outage'));
        $worker = $this->worker($handler);
        $envelope = MessageEnvelopeFactory::make('test.temporary');
        $task = FakeReceivedTask::fromEnvelope($envelope);

        $worker->process($task);
        self::assertSame(1, $task->ackCount);
        self::assertSame(0, $task->nackCount);
        self::assertSame(0, $task->requeueCount);

        self::assertSame(1, $handler->calls);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM processed_messages'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM dead_letter_messages'));

        $definition = static::getContainer()->get(MessagingConfig::class)->queue('app.processing');
        $retryCounts = [];
        foreach (static::getContainer()->get(MessagingConfig::class)->allRetryTtls($definition) as $ttl) {
            $count = $this->rabbit->count(RabbitTopology::retryQueueName('app.processing', $ttl));
            if ($count > 0) {
                $retryCounts[$ttl] = $count;
            }
        }
        self::assertCount(1, $retryCounts, 'Exactly one bounded delay lane must hold the retry.');
        self::assertSame(1, array_sum($retryCounts));

        // The classic TTL queue dead-letters the message back to the work queue when the delay expires.
        $deadline = microtime(true) + 12.0;
        while (0 === $this->rabbit->count('app.processing') && microtime(true) < $deadline) {
            usleep(200_000);
        }
        self::assertSame(1, $this->rabbit->count('app.processing'), 'Retry must return to the original work queue after its TTL.');
        $returned = $this->rabbit->getOne('app.processing');
        self::assertNotNull($returned);
        $retryEnvelope = MessageEnvelope::fromJson($returned->getBody());
        self::assertSame($envelope->messageId, $retryEnvelope->messageId);
        self::assertSame(2, $retryEnvelope->attempt());
        self::assertSame(0, $this->rabbit->count('app.processing.dlq'));
    }

    public function testPermanentFailureGoesToDlqAndIsAcked(): void
    {
        $handler = new ScriptedHandler('test.permanent', new PermanentException('invalid business input'));
        $worker = $this->worker($handler);
        $envelope = MessageEnvelopeFactory::make('test.permanent');
        $task = FakeReceivedTask::fromEnvelope($envelope);

        $worker->process($task);
        self::assertSame(1, $task->ackCount);

        self::assertSame(1, $this->rabbit->count('app.processing.dlq'));
        self::assertSame(0, $this->rabbit->count('app.processing'));
        foreach (static::getContainer()->get(MessagingConfig::class)->allRetryTtls(static::getContainer()->get(MessagingConfig::class)->queue('app.processing')) as $ttl) {
            self::assertSame(0, $this->rabbit->count(RabbitTopology::retryQueueName('app.processing', $ttl)));
        }

        $message = $this->rabbit->getOne('app.processing.dlq');
        self::assertNotNull($message);
        $dlqEnvelope = MessageEnvelope::fromJson($message->getBody());
        self::assertSame($envelope->messageId, $dlqEnvelope->messageId);
        self::assertSame('permanent', $dlqEnvelope->header('dlq_failure_class'));
        self::assertSame('app.processing', $dlqEnvelope->header('dlq_original_queue'));
        self::assertSame('dlq_app_processing', $dlqEnvelope->header('pool'));
        self::assertNotEmpty($dlqEnvelope->header('dlq_event_id'));
    }

    public function testUnknownFailureStopsAfterMaxAttempts(): void
    {
        $handler = new ScriptedHandler('test.unknown', new \RuntimeException('unexpected'));
        $worker = $this->worker($handler);
        $envelope = MessageEnvelopeFactory::make('test.unknown')->withHeaders(['attempt' => '5']);
        $task = FakeReceivedTask::fromEnvelope($envelope);

        $worker->process($task);
        self::assertSame(1, $task->ackCount);

        self::assertSame(1, $this->rabbit->count('app.processing.dlq'));
        $message = $this->rabbit->getOne('app.processing.dlq');
        self::assertNotNull($message);
        self::assertSame('unknown', MessageEnvelope::fromJson($message->getBody())->header('dlq_failure_class'));
    }

    private function worker(ScriptedHandler $handler): JobWorker
    {
        $services = static::getContainer();
        $handlerType = $handler;
        // The handler's message type can be read only by executing it; the test passes the type explicitly via registry matching.
        $reflection = new \ReflectionProperty(ScriptedHandler::class, 'messageType');
        $type = $reflection->getValue($handlerType);
        \assert(\is_string($type));

        return new JobWorker(
            new JobExecutor($this->db, new HandlerRegistry([$handler]), new ErrorClassifier(), new Clock()),
            $services->get(ErrorClassifier::class),
            $services->get(MessagingConfig::class),
            $services->get(ReliablePublisher::class),
            $services->get(DlqArchiver::class),
            $services->get(OperationRuntime::class),
            $services->get(ChannelLoggerFactory::class),
            $services->get(SentryReporter::class),
            $services->get(SensitiveDataRedactor::class),
            $services->get(Tracing::class),
            $services->get(MetricsRecorder::class),
        );
    }
}
