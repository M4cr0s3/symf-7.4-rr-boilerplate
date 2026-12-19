<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Clock\Clock;
use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Database\OutboxRepository;
use App\Infrastructure\Database\QueryInstrumentationMiddleware;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Logging\SensitiveDataRedactor;
use App\Infrastructure\Messaging\MessagingConfig;
use App\Infrastructure\Messaging\OutboxPublisher;
use App\Infrastructure\Messaging\ReliablePublisher;
use App\Infrastructure\Observability\CriticalAlertNotifier;
use App\Infrastructure\Observability\SentryReporter;
use App\Infrastructure\Observability\Tracing;
use App\Infrastructure\Runtime\OperationRuntime;
use App\Tests\Support\IntegrationTestCase;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

final class OutboxPublisherTracingTest extends IntegrationTestCase
{
    public function testIdlePollGroupsAllQueriesUnderOneRootSpan(): void
    {
        $storage = new \ArrayObject();
        $provider = new TracerProvider(
            spanProcessors: new SimpleSpanProcessor(new InMemoryExporter($storage)),
            resource: ResourceInfo::create(Attributes::create(['service.name' => 'phpunit'])),
        );
        $tracing = new Tracing($provider, 'phpunit');
        $services = static::getContainer();

        $runtimeConfig = $services->get(RuntimeConfig::class);
        self::assertInstanceOf(RuntimeConfig::class, $runtimeConfig);
        $loggers = $services->get(ChannelLoggerFactory::class);
        self::assertInstanceOf(ChannelLoggerFactory::class, $loggers);
        $publisher = $services->get(ReliablePublisher::class);
        self::assertInstanceOf(ReliablePublisher::class, $publisher);
        $queues = $services->get(MessagingConfig::class);
        self::assertInstanceOf(MessagingConfig::class, $queues);
        $sentry = $services->get(SentryReporter::class);
        self::assertInstanceOf(SentryReporter::class, $sentry);
        $runtime = $services->get(OperationRuntime::class);
        self::assertInstanceOf(OperationRuntime::class, $runtime);
        $redactor = $services->get(SensitiveDataRedactor::class);
        self::assertInstanceOf(SensitiveDataRedactor::class, $redactor);
        $alerts = $services->get(CriticalAlertNotifier::class);
        self::assertInstanceOf(CriticalAlertNotifier::class, $alerts);

        $connection = DriverManager::getConnection(
            $this->db->getParams(),
            new Configuration()->setMiddlewares([
                new QueryInstrumentationMiddleware($tracing, $loggers, $runtimeConfig),
            ]),
        );
        $outbox = new OutboxPublisher(
            new OutboxRepository($connection),
            $publisher,
            $queues,
            $runtimeConfig,
            new Clock(),
            $loggers,
            $sentry,
            $runtime,
            $redactor,
            $tracing,
            $alerts,
        );

        self::assertSame(0, $outbox->publishBatch());
        $provider->forceFlush();
        self::assertFalse(Span::getCurrent()->getContext()->isValid(), 'The poll span must detach after the batch.');

        $pollSpans = [];
        $querySpans = [];
        foreach ($storage as $span) {
            self::assertInstanceOf(SpanDataInterface::class, $span);
            if ('outbox.poll' === $span->getName()) {
                $pollSpans[] = $span;
            } elseif ('db.query' === $span->getName()) {
                $querySpans[] = $span;
            }
        }

        self::assertCount(1, $pollSpans, 'One poll tick must produce exactly one outbox.poll root span.');
        $poll = $pollSpans[0];
        self::assertFalse($poll->getParentContext()->isValid());
        self::assertSame($runtimeConfig->outboxBatchSize, $poll->getAttributes()->get('outbox.batch_size'));
        self::assertCount(3, $querySpans, 'The idle poll runs two lease-recovery UPDATEs and one claim SELECT.');

        $pollTraceId = $poll->getContext()->getTraceId();
        $pollSpanId = $poll->getContext()->getSpanId();
        foreach ($querySpans as $query) {
            self::assertSame($pollTraceId, $query->getContext()->getTraceId());
            self::assertSame($pollSpanId, $query->getParentContext()->getSpanId());
        }
    }
}
