<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Message\MessageEnvelope;
use App\Infrastructure\Messaging\AmqpConnectionFactory;
use App\Infrastructure\Messaging\AmqpWireCodec;
use App\Infrastructure\Messaging\MessagingConfig;
use App\Infrastructure\Messaging\PublishException;
use App\Infrastructure\Messaging\ReliablePublisher;
use App\Infrastructure\Observability\Tracing;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\MessageEnvelopeFactory;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

final class ReliablePublisherTest extends IntegrationTestCase
{
    public function testMandatoryPublishPropagatesTraceparentAndPersistentProperties(): void
    {
        $storage = new \ArrayObject();
        $provider = new TracerProvider(
            spanProcessors: new SimpleSpanProcessor(new InMemoryExporter($storage)),
            resource: ResourceInfo::create(Attributes::create(['service.name' => 'phpunit'])),
        );
        $tracing = new Tracing($provider, 'phpunit');
        $connections = static::getContainer()->get(AmqpConnectionFactory::class);
        $queues = static::getContainer()->get(MessagingConfig::class);
        self::assertInstanceOf(AmqpConnectionFactory::class, $connections);
        self::assertInstanceOf(MessagingConfig::class, $queues);
        $publisher = new ReliablePublisher($connections, $tracing, new AmqpWireCodec());
        $definition = $queues->queue('app.processing');
        $envelope = MessageEnvelopeFactory::make('test.trace');

        $root = $tracing->startRootSpan('phpunit.root');
        $traceId = $tracing->currentIds()['trace_id'];
        self::assertNotNull($traceId);
        try {
            $publisher->publish($envelope, $definition->name, $definition->name, $definition->poolName());
        } finally {
            $root->end();
            $provider->forceFlush();
        }

        self::assertSame(1, $this->rabbit->count('app.processing'));
        $message = $this->rabbit->getOne('app.processing');
        self::assertNotNull($message);
        self::assertSame('application/json', $message->get('content_type'));
        self::assertSame(2, $message->get('delivery_mode'));
        self::assertSame($envelope->messageId, $message->get('message_id'));
        $wire = MessageEnvelope::fromJson($message->getBody());
        self::assertSame($definition->poolName(), $wire->header('pool'));
        self::assertStringStartsWith('00-'.$traceId.'-', $wire->header('traceparent') ?? '');
        $spanNames = [];
        foreach ($storage as $span) {
            $spanNames[] = $span->getName();
        }
        self::assertContains('phpunit.root', $spanNames);
        self::assertContains('rabbitmq.publish', $spanNames);
    }

    public function testUnroutableMandatoryMessageIsReturnedAndRejected(): void
    {
        $publisher = static::getContainer()->get(ReliablePublisher::class);
        self::assertInstanceOf(ReliablePublisher::class, $publisher);
        $envelope = MessageEnvelopeFactory::make('test.unroutable');

        try {
            $publisher->publish($envelope, 'app.processing', 'definitely.unroutable.routing.key', 'work_app_processing');
            self::fail('Mandatory publication without a bound queue must fail.');
        } catch (PublishException $exception) {
            self::assertStringContainsString('returned as unroutable', $exception->getMessage());
            self::assertFalse($exception->ambiguous);
        }

        self::assertSame(0, $this->rabbit->count('app.processing'));
    }
}
