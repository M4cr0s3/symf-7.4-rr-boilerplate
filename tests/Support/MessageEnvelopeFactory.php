<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Domain\Message\MessageEnvelope;
use Symfony\Component\Uid\Uuid;

final class MessageEnvelopeFactory
{
    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $headers
     */
    public static function make(string $messageType = 'test.scripted', array $payload = ['value' => 1], array $headers = []): MessageEnvelope
    {
        return new MessageEnvelope(
            messageId: Uuid::v7()->toRfc4122(),
            messageType: $messageType,
            schemaVersion: 1,
            correlationId: Uuid::v7()->toRfc4122(),
            createdAt: '2026-12-19T12:00:00Z',
            payload: $payload,
            headers: $headers + ['attempt' => '1'],
        );
    }
}
