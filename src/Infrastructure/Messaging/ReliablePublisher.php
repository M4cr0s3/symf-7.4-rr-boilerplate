<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Domain\Message\MessageEnvelope;
use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\Tracing;
use OpenTelemetry\API\Trace\SpanKind;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPAbstractCollection;

/**
 * Durable publication with publisher confirms and mandatory routing checks.
 *
 * A confirm proves broker handling, not routing. Every direct publish therefore
 * sets mandatory=true and waits for both confirms and basic.return frames.
 */
final class ReliablePublisher
{
    /**
     * php-amqplib applies the timeout to every wait iteration. Small slices let
     * the outer deadline check stop waiting even if a return frame and a
     * confirm arrive in separate iterations.
     */
    private const CONFIRM_POLL_SECONDS = 0.1;

    private ?AMQPStreamConnection $connection = null;

    private ?AMQPChannel $channel = null;

    private readonly AmqpWireCodec $codec;

    private readonly RuntimeConfig $config;

    public function __construct(
        private readonly AmqpConnectionFactory $connections,
        private readonly Tracing $tracing,
        AmqpWireCodec $codec = new AmqpWireCodec(),
        private readonly ?ChannelLoggerFactory $loggers = null,
        ?RuntimeConfig $config = null,
    ) {
        $this->codec = $codec;
        $this->config = $config ?? RuntimeConfig::fromEnvironment();
    }

    /**
     * @param array<string, scalar|null> $attributes
     */
    public function publish(MessageEnvelope $envelope, string $pipeline, string $routingKey, string $pool = 'workers', array $attributes = []): void
    {
        $span = $this->tracing->startSpan('rabbitmq.publish', array_replace([
            'messaging.system' => 'rabbitmq',
            'messaging.operation.type' => 'publish',
            'messaging.destination.name' => MessagingConfig::EXCHANGE,
            'messaging.rabbitmq.destination.routing_key' => $routingKey,
            'messaging.message.type' => $envelope->messageType,
        ], $attributes), SpanKind::KIND_PRODUCER);
        $error = null;
        $startedAt = hrtime(true);

        try {
            // The producer span's context becomes the AMQP traceparent consumed by the worker.
            $headers = $span->inject($envelope->headers);
            $wireEnvelope = new MessageEnvelope(
                $envelope->messageId,
                $envelope->messageType,
                $envelope->schemaVersion,
                $envelope->correlationId,
                $envelope->createdAt,
                $envelope->payload,
                $headers,
            );
            $message = $this->codec->encode($wireEnvelope, $pipeline, $pool);
            $this->send($message, MessagingConfig::EXCHANGE, $routingKey, $this->deadline());
            $this->log('info', 'rabbitmq.published', [
                'exchange' => MessagingConfig::EXCHANGE,
                'routing_key' => $routingKey,
                'message_type' => $envelope->messageType,
                'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
            ]);
        } catch (\Throwable $exception) {
            $error = $exception;
            $this->log('error', 'rabbitmq.publish_failed', [
                'exchange' => MessagingConfig::EXCHANGE,
                'routing_key' => $routingKey,
                'message_type' => $envelope->messageType,
                'exception' => $exception,
            ]);
            throw $exception;
        } finally {
            $span->end($error);
        }
    }

    /**
     * Low-level path for malformed payloads that cannot be represented as an envelope.
     * The original bytes are preserved for DLQ inspection.
     *
     * @param array<string, mixed> $headers simple string values
     */
    public function publishRaw(string $body, string $routingKey, string $messageType, string $messageId, string $correlationId, array $headers, string $pipeline, string $pool = 'dlq'): void
    {
        $normalizedHeaders = [];
        foreach ($headers as $key => $value) {
            $normalizedHeaders[(string) $key] = [(string) $value];
        }
        $applicationHeaders = new \PhpAmqpLib\Wire\AMQPTable();
        $applicationHeaders->set('rr_id', $messageId);
        $applicationHeaders->set('rr_job', $messageType);
        $applicationHeaders->set('rr_pipeline', $pipeline);
        $applicationHeaders->set('rr_headers', json_encode($normalizedHeaders, JSON_THROW_ON_ERROR), AMQPAbstractCollection::T_BYTES);
        $applicationHeaders->set('rr_delay', 0);
        $applicationHeaders->set('rr_priority', 10);
        $applicationHeaders->set('rr_auto_ack', false);
        $message = new AMQPMessage($body, [
            'content_type' => 'application/json',
            'content_encoding' => 'UTF-8',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'timestamp' => time(),
            'message_id' => $messageId,
            'correlation_id' => $correlationId,
            'type' => $messageType,
            'application_headers' => $applicationHeaders,
        ]);
        try {
            $this->send($message, MessagingConfig::EXCHANGE, $routingKey, $this->deadline());
            $this->log('warning', 'rabbitmq.published_raw', [
                'exchange' => MessagingConfig::EXCHANGE,
                'routing_key' => $routingKey,
                'message_type' => $messageType,
            ]);
        } catch (\Throwable $exception) {
            $this->log('error', 'rabbitmq.publish_failed', [
                'exchange' => MessagingConfig::EXCHANGE,
                'routing_key' => $routingKey,
                'message_type' => $messageType,
                'exception' => $exception,
            ]);
            throw $exception;
        }
    }

    /**
     * @param int $deadline hrtime() nanoseconds shared by connect, channel RPCs
     *                      and the publisher-confirm wait
     */
    private function send(AMQPMessage $message, string $exchange, string $routingKey, int $deadline): void
    {
        $acked = 0;
        $nacked = 0;
        $returned = [];

        try {
            $channel = $this->channel($deadline);
            $channel->set_ack_handler(static function () use (&$acked): void {
                ++$acked;
            });
            $channel->set_nack_handler(static function () use (&$nacked): void {
                ++$nacked;
            });
            $channel->set_return_listener(static function (int $replyCode, string $replyText, string $returnedExchange, string $returnedRoutingKey) use (&$returned): void {
                $returned[] = [
                    'reply_code' => $replyCode,
                    'reply_text' => $replyText,
                    'exchange' => $returnedExchange,
                    'routing_key' => $returnedRoutingKey,
                ];
            });

            $this->remainingSeconds($deadline);
            $channel->basic_publish($message, $exchange, $routingKey, true, false);
            $this->awaitConfirmation($channel, $deadline);
        } catch (AMQPTimeoutException $exception) {
            $this->disconnect(true);
            throw new PublishException('Publisher confirm timed out; delivery outcome is ambiguous.', true, $exception);
        } catch (\Throwable $exception) {
            $this->disconnect(true);
            throw new PublishException('AMQP publish failed; delivery outcome is ambiguous.', true, $exception);
        }

        if ([] !== $returned) {
            $this->disconnect();
            throw new PublishException('Message was returned as unroutable by the broker.', false);
        }
        if ($nacked > 0 || 0 === $acked) {
            $this->disconnect();
            throw new PublishException('Broker negatively acknowledged or did not confirm the message.', $nacked > 0);
        }
    }

    private function awaitConfirmation(AMQPChannel $channel, int $deadline): void
    {
        while (true) {
            $remaining = $this->remainingSeconds($deadline);
            try {
                $channel->wait_for_pending_acks_returns(min($remaining, self::CONFIRM_POLL_SECONDS));

                return;
            } catch (AMQPTimeoutException $exception) {
                if (hrtime(true) >= $deadline) {
                    throw $exception;
                }
                // The slice expired, not the configured publish budget.
            }
        }
    }

    private function deadline(): int
    {
        $timeout = $this->config->outboxPublishTimeout;
        if ($timeout <= 0.0) {
            throw new PublishException('OUTBOX_PUBLISH_TIMEOUT must be positive.', false);
        }

        return hrtime(true) + (int) ceil($timeout * 1_000_000_000);
    }

    private function remainingSeconds(int $deadline): float
    {
        $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
        if ($remaining <= 0.0) {
            throw new AMQPTimeoutException('Publishing exceeded OUTBOX_PUBLISH_TIMEOUT.');
        }

        return $remaining;
    }

    private function channel(int $deadline): AMQPChannel
    {
        if (null === $this->connection || !$this->connection->isConnected() || null === $this->channel || !$this->channel->is_open()) {
            $this->disconnect(true);
            // One budget covers TCP/auth handshake, channel setup and the
            // publisher-confirm wait; the remaining time shrinks after connect.
            $this->connection = $this->connections->connect($this->remainingSeconds($deadline), 'outbox-publisher');
            $this->remainingSeconds($deadline);
            $this->channel = $this->connection->channel();
            $this->channel->confirm_select();
            $this->remainingSeconds($deadline);
        }

        return $this->channel;
    }

    public function disconnect(bool $force = false): void
    {
        if ($force) {
            try {
                // Skip graceful AMQP close waits when the connection already
                // failed or the publish budget is exhausted: the socket close
                // is immediate and the outcome is ambiguous anyway.
                $this->connection?->getIO()->close();
            } catch (\Throwable) {
            }
            $this->channel = null;
            $this->connection = null;

            return;
        }
        try {
            if (null !== $this->channel && $this->channel->is_open()) {
                $this->channel->close();
            }
        } catch (\Throwable) {
        }
        try {
            if (null !== $this->connection && $this->connection->isConnected()) {
                $this->connection->close();
            }
        } catch (\Throwable) {
        }
        $this->channel = null;
        $this->connection = null;
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context): void
    {
        if (null === $this->loggers) {
            return;
        }
        try {
            $this->loggers->get('rabbitmq')->log($level, $message, $context);
        } catch (\Throwable) {
        }
    }
}
