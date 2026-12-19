<?php

declare(strict_types=1);

namespace App\Infrastructure\Observability;

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ScopeInterface;

final class SpanHandle
{
    private bool $ended = false;

    public function __construct(
        private readonly SpanInterface $span,
        private readonly ScopeInterface $scope,
        private readonly TraceContextPropagator $propagator,
    ) {
    }

    public function end(?\Throwable $error = null): void
    {
        if ($this->ended) {
            return;
        }
        $this->ended = true;

        try {
            if (null !== $error) {
                $this->span->recordException($error);
                $this->span->setStatus(StatusCode::STATUS_ERROR, $error::class);
            }
        } finally {
            $this->span->end();
            $this->scope->detach();
        }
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
}
