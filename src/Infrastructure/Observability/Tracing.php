<?php

declare(strict_types=1);

namespace App\Infrastructure\Observability;

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\TracerProvider;

final class Tracing
{
    private readonly TracerInterface $tracer;

    private readonly TraceContextPropagator $propagator;

    public function __construct(private readonly TracerProvider $provider, string $name = 'api-skeleton')
    {
        $this->tracer = $provider->getTracer($name);
        $this->propagator = TraceContextPropagator::getInstance();
    }

    /**
     * @param array<string, string>      $headers
     * @param array<string, scalar|null> $attributes
     * @param 0|1|2|3|4                  $kind
     */
    public function startRootSpan(string $name, array $headers = [], array $attributes = [], int $kind = SpanKind::KIND_SERVER): SpanHandle
    {
        $parent = $this->propagator->extract($headers);
        $span = $this->tracer->spanBuilder($name)
            ->setParent($parent)
            ->setSpanKind($kind)
            ->setAttributes($attributes)
            ->startSpan();
        try {
            $scope = $span->activate();
        } catch (\Throwable $error) {
            $span->end();

            throw $error;
        }

        return new SpanHandle($span, $scope, $this->propagator);
    }

    /**
     * Starts a child span of the operation's active span.
     *
     * @param array<string, scalar|null> $attributes
     * @param 0|1|2|3|4                  $kind
     */
    public function startSpan(string $name, array $attributes = [], int $kind = SpanKind::KIND_INTERNAL): SpanHandle
    {
        $span = $this->tracer->spanBuilder($name)
            ->setParent(Context::getCurrent())
            ->setSpanKind($kind)
            ->setAttributes($attributes)
            ->startSpan();
        try {
            $scope = $span->activate();
        } catch (\Throwable $error) {
            $span->end();

            throw $error;
        }

        return new SpanHandle($span, $scope, $this->propagator);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    public function inject(array $headers = []): array
    {
        $carrier = $headers;
        $this->propagator->inject($carrier);

        return array_map(static fn (mixed $value): string => (string) $value, $carrier);
    }

    /**
     * @return array{trace_id: string|null, span_id: string|null}
     */
    public function currentIds(): array
    {
        $spanContext = Span::getCurrent()->getContext();
        if (!$spanContext->isValid()) {
            return ['trace_id' => null, 'span_id' => null];
        }

        return ['trace_id' => $spanContext->getTraceId(), 'span_id' => $spanContext->getSpanId()];
    }

    public function forceFlush(): bool
    {
        return $this->provider->forceFlush();
    }

    public function shutdown(): bool
    {
        return $this->provider->shutdown();
    }
}
