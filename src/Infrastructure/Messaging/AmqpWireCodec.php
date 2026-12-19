<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Domain\Message\MessageEnvelope;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPAbstractCollection;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * Adapts the application envelope to the exact AMQP layout consumed by RoadRunner Jobs.
 * Direct publication is used because RoadRunner's producer does not expose mandatory returns.
 */
final class AmqpWireCodec
{
    public const DEFAULT_PRIORITY = 10;

    public function encode(MessageEnvelope $envelope, string $pipeline, string $pool = 'workers', int $priority = self::DEFAULT_PRIORITY): AMQPMessage
    {
        $headers = $envelope->headers;
        $headers += [
            'message_id' => $envelope->messageId,
            'message_type' => $envelope->messageType,
            'schema_version' => (string) $envelope->schemaVersion,
            'correlation_id' => $envelope->correlationId,
            'created_at' => $envelope->createdAt,
        ];
        $headers['pool'] = $pool;
        $wireEnvelope = $envelope->withHeaders($headers);

        $rrHeaders = [];
        foreach ($wireEnvelope->headers as $key => $value) {
            $rrHeaders[$key] = [(string) $value];
        }

        $applicationHeaders = new AMQPTable();
        $applicationHeaders->set('rr_id', $wireEnvelope->messageId);
        $applicationHeaders->set('rr_job', $wireEnvelope->messageType);
        $applicationHeaders->set('rr_pipeline', $pipeline);
        // RoadRunner unpacks rr_headers only when the AMQP field is a byte array ('x').
        $applicationHeaders->set(
            'rr_headers',
            json_encode($rrHeaders, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            AMQPAbstractCollection::T_BYTES,
        );
        $applicationHeaders->set('rr_delay', 0);
        $applicationHeaders->set('rr_priority', $priority);
        $applicationHeaders->set('rr_auto_ack', false);

        return new AMQPMessage($wireEnvelope->toJson(), [
            'content_type' => 'application/json',
            'content_encoding' => 'UTF-8',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'timestamp' => time(),
            'message_id' => $wireEnvelope->messageId,
            'correlation_id' => $wireEnvelope->correlationId,
            'type' => $wireEnvelope->messageType,
            'application_headers' => $applicationHeaders,
        ]);
    }
}
