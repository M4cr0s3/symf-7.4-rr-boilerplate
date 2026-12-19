<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Observability;

use App\Infrastructure\Observability\Tracing;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

final class TracingTest extends TestCase
{
    public function testNestedSpansUseTheSameTraceAndDetachOnEveryExitPath(): void
    {
        $storage = new \ArrayObject();
        $provider = new TracerProvider(
            spanProcessors: new SimpleSpanProcessor(new InMemoryExporter($storage)),
            resource: ResourceInfo::create(Attributes::create(['service.name' => 'phpunit'])),
        );
        $tracing = new Tracing($provider, 'phpunit');
        self::assertFalse(Span::getCurrent()->getContext()->isValid());

        $root = $tracing->startRootSpan('root');
        $rootContext = Span::getCurrent()->getContext();
        self::assertTrue($rootContext->isValid());
        $child = $tracing->startSpan('child');
        self::assertSame($rootContext->getTraceId(), Span::getCurrent()->getContext()->getTraceId());
        self::assertNotSame($rootContext->getSpanId(), Span::getCurrent()->getContext()->getSpanId());

        $child->end(new \RuntimeException('expected test error'));
        self::assertTrue(Span::getCurrent()->getContext()->isValid());
        self::assertSame($rootContext->getSpanId(), Span::getCurrent()->getContext()->getSpanId());
        $root->end();
        self::assertFalse(Span::getCurrent()->getContext()->isValid(), 'Ending the root span must restore the previous empty context.');

        $provider->forceFlush();
        self::assertCount(2, $storage);
    }
}
