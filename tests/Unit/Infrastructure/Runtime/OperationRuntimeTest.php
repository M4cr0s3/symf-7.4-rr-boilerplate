<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Runtime;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Logging\SensitiveDataRedactor;
use App\Infrastructure\Observability\SentryReporter;
use App\Infrastructure\Observability\Tracing;
use App\Infrastructure\Runtime\OperationContextHolder;
use App\Infrastructure\Runtime\OperationRuntime;
use Doctrine\Persistence\ManagerRegistry;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class OperationRuntimeTest extends TestCase
{
    public function testFailedSpanInitializationDoesNotLeakTheOperationContext(): void
    {
        $holder = new OperationContextHolder();
        $provider = new TracerProvider(spanProcessors: new class implements SpanProcessorInterface {
            public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
            {
                throw new \RuntimeException('tracing unavailable');
            }

            public function onEnd(ReadableSpanInterface $span): void
            {
            }

            public function forceFlush(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }

            public function shutdown(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }
        });
        $runtime = new OperationRuntime(
            $holder,
            new Tracing($provider, 'phpunit'),
            new SentryReporter(RuntimeConfig::fromEnvironment(), new SensitiveDataRedactor()),
            $this->createMock(ManagerRegistry::class),
            new ChannelLoggerFactory($this->createMock(ContainerInterface::class)),
        );

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $runtime->begin('http', 'HTTP GET');
                self::fail('The failing span processor must make begin() throw.');
            } catch (\RuntimeException $error) {
                self::assertSame('tracing unavailable', $error->getMessage());
            }

            self::assertNull($holder->get(), 'A failed begin() must release the operation context.');
            self::assertFalse(Span::getCurrent()->getContext()->isValid(), 'A failed begin() must not leave an active OTel scope.');
        }
    }
}
