<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Config;

use App\Infrastructure\Config\RuntimeConfig;
use PHPUnit\Framework\TestCase;

final class RuntimeConfigTest extends TestCase
{
    public function testTracesEndpointFallsBackToGenericOtlpEndpointWhenEmpty(): void
    {
        $previous = [
            'OTEL_EXPORTER_OTLP_ENDPOINT' => $_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT'] ?? null,
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => $_SERVER['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'] ?? null,
        ];
        try {
            $_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT'] = $_ENV['OTEL_EXPORTER_OTLP_ENDPOINT'] = 'http://collector:4318';
            $_SERVER['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'] = $_ENV['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'] = '';
            self::assertSame('http://collector:4318', RuntimeConfig::fromEnvironment()->otelEndpoint);

            $_SERVER['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'] = $_ENV['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'] = 'http://traces:4318/custom';
            self::assertSame('http://traces:4318/custom', RuntimeConfig::fromEnvironment()->otelEndpoint);
        } finally {
            foreach ($previous as $key => $value) {
                if (null === $value) {
                    unset($_SERVER[$key], $_ENV[$key]);
                } else {
                    $_SERVER[$key] = $_ENV[$key] = $value;
                }
            }
        }
    }
}
