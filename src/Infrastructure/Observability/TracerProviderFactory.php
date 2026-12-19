<?php

declare(strict_types=1);

namespace App\Infrastructure\Observability;

use App\Infrastructure\Config\RuntimeConfig;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\Sampler\TraceIdRatioBasedSampler;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

final class TracerProviderFactory
{
    public static function create(RuntimeConfig $config): TracerProvider
    {
        $resource = ResourceInfo::create(Attributes::create(array_filter([
            'service.name' => $config->otelServiceName,
            'service.version' => $config->releaseVersion,
            'service.instance.id' => gethostname() ?: null,
            'deployment.environment.name' => $config->environment,
        ], static fn (?string $value): bool => null !== $value && '' !== $value)));

        if ('' === trim($config->otelEndpoint)) {
            return new TracerProvider(
                spanProcessors: [],
                sampler: new AlwaysOffSampler(),
                resource: $resource,
            );
        }

        $endpoint = rtrim($config->otelEndpoint, '/');
        if (!str_ends_with($endpoint, '/v1/traces')) {
            $endpoint .= '/v1/traces';
        }

        $transport = new OtlpHttpTransportFactory()->create(
            $endpoint,
            'application/x-protobuf',
            [],
            null,
            5.0,
        );
        $exporter = new SpanExporter($transport);
        $processor = 'simple' === $config->otelProcessor
            ? new SimpleSpanProcessor($exporter)
            : BatchSpanProcessor::builder($exporter)->build();

        return new TracerProvider(
            spanProcessors: [$processor],
            sampler: new ParentBased(new TraceIdRatioBasedSampler($config->otelSamplerRatio)),
            resource: $resource,
        );
    }
}
