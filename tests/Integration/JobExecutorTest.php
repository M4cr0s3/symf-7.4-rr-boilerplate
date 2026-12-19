<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Exception\TemporaryException;
use App\Infrastructure\Clock\Clock;
use App\Infrastructure\Messaging\ErrorCategory;
use App\Infrastructure\Messaging\ErrorClassifier;
use App\Infrastructure\Messaging\HandlerRegistry;
use App\Infrastructure\Messaging\JobExecutor;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\MessageEnvelopeFactory;
use App\Tests\Support\ScriptedHandler;

final class JobExecutorTest extends IntegrationTestCase
{
    public function testBusinessChangeAndProcessedMarkerCommitTogetherAndDuplicateSkipsHandler(): void
    {
        $handler = new ScriptedHandler('test.scripted', null, function (): void {
            $this->db->insert('examples', [
                'id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2301',
                'name' => 'idempotent',
                'description' => null,
                'status' => 'processed',
                'created_at' => '2026-12-19 12:00:00.000000',
                'processed_at' => '2026-12-19 12:00:01.000000',
            ]);
        });
        $executor = new JobExecutor($this->db, new HandlerRegistry([$handler]), new ErrorClassifier(), new Clock());
        $envelope = MessageEnvelopeFactory::make('test.scripted');

        $first = $executor->execute($envelope);
        self::assertTrue($first->success);
        self::assertFalse($first->duplicate);
        self::assertSame(1, $handler->calls);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM processed_messages WHERE message_id = ?', [$envelope->messageId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM examples'));

        $second = $executor->execute($envelope);
        self::assertTrue($second->success);
        self::assertTrue($second->duplicate);
        self::assertSame(1, $handler->calls);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM processed_messages WHERE message_id = ?', [$envelope->messageId]));
    }

    public function testHandlerExceptionRollsBackBusinessChangeAndProcessedMarker(): void
    {
        $handler = new ScriptedHandler('test.rollback', new TemporaryException('retry later'), function (): void {
            $this->db->insert('examples', [
                'id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2302',
                'name' => 'rolled back',
                'description' => null,
                'status' => 'processed',
                'created_at' => '2026-12-19 12:00:00.000000',
                'processed_at' => '2026-12-19 12:00:01.000000',
            ]);
        });
        $executor = new JobExecutor($this->db, new HandlerRegistry([$handler]), new ErrorClassifier(), new Clock());
        $envelope = MessageEnvelopeFactory::make('test.rollback');

        $result = $executor->execute($envelope);
        self::assertFalse($result->success);
        self::assertSame(ErrorCategory::Transient, $result->category);
        self::assertInstanceOf(TemporaryException::class, $result->error);
        self::assertSame(1, $handler->calls);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM examples'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM processed_messages'));
        self::assertFalse($this->db->isTransactionActive());
    }

    public function testUnknownMessageTypeIsPermanentFailure(): void
    {
        $executor = new JobExecutor($this->db, new HandlerRegistry([]), new ErrorClassifier(), new Clock());
        $result = $executor->execute(MessageEnvelopeFactory::make('test.none'));

        self::assertFalse($result->success);
        self::assertSame(ErrorCategory::Permanent, $result->category);
        self::assertStringContainsString('No handler is registered', $result->error?->getMessage() ?? '');
    }
}
