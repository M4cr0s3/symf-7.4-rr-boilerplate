<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\Exception\InvalidMessageException;
use App\Domain\Message\MessageEnvelope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageEnvelopeTest extends TestCase
{
    public function testJsonRoundTripAndHeaderUpdate(): void
    {
        $envelope = $this->envelope();
        $parsed = MessageEnvelope::fromJson($envelope->toJson());

        self::assertSame($envelope->messageId, $parsed->messageId);
        self::assertSame('skeleton.example.requested', $parsed->messageType);
        self::assertSame(['example_id' => 'x'], $parsed->payload);
        self::assertSame('1', $parsed->header('attempt'));
        self::assertSame(1, $parsed->attempt());

        $changed = $envelope->withHeaders(['attempt' => '2']);
        self::assertSame('1', $envelope->header('attempt'));
        self::assertSame('2', $changed->header('attempt'));
        self::assertSame(2, $changed->attempt());
    }

    public function testEmptyObjectPayloadAndHeadersAreAccepted(): void
    {
        $json = json_encode([
            'message_id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a34',
            'message_type' => 'test.empty',
            'schema_version' => 1,
            'correlation_id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a35',
            'created_at' => '2026-12-19T12:00:00Z',
            'payload' => new \stdClass(),
            'headers' => new \stdClass(),
        ], JSON_THROW_ON_ERROR);

        $parsed = MessageEnvelope::fromJson($json);

        self::assertSame([], $parsed->payload);
        self::assertSame([], $parsed->headers);
        self::assertSame(1, $parsed->attempt());
    }

    #[DataProvider('invalidMessages')]
    public function testInvalidEnvelopesAreRejected(string $json, string $expectedMessage): void
    {
        $this->expectException(InvalidMessageException::class);
        $this->expectExceptionMessage($expectedMessage);
        MessageEnvelope::fromJson($json);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidMessages(): iterable
    {
        $base = [
            'message_id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a34',
            'message_type' => 'test.event',
            'schema_version' => 1,
            'correlation_id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a35',
            'created_at' => '2026-12-19T12:00:00Z',
            'payload' => [],
            'headers' => [],
        ];
        yield 'broken json' => ['{nope', 'not valid JSON'];
        yield 'unsupported schema' => [json_encode(['schema_version' => 2] + $base, JSON_THROW_ON_ERROR), 'Unsupported message schema_version'];
        yield 'bad message id' => [json_encode(['message_id' => 'not-a-uuid'] + $base, JSON_THROW_ON_ERROR), 'message_id must be a UUID'];
        yield 'bad correlation id' => [json_encode(['correlation_id' => 'x'] + $base, JSON_THROW_ON_ERROR), 'correlation_id must be a UUID'];
        yield 'bad timestamp' => [json_encode(['created_at' => 'not-a-date'] + $base, JSON_THROW_ON_ERROR), 'created_at must be an ISO-8601 timestamp'];
        yield 'non-string header' => [json_encode(['headers' => ['attempt' => 1]] + $base, JSON_THROW_ON_ERROR), 'string-to-string'];
    }

    private function envelope(): MessageEnvelope
    {
        return new MessageEnvelope(
            messageId: '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a34',
            messageType: 'skeleton.example.requested',
            schemaVersion: 1,
            correlationId: '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a35',
            createdAt: '2026-12-19T12:00:00Z',
            payload: ['example_id' => 'x'],
            headers: ['attempt' => '1', 'traceparent' => '00-abc-def-01'],
        );
    }
}
