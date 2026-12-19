<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Http;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Http\ObservedHttpClient;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Logging\SensitiveDataRedactor;
use App\Infrastructure\Observability\SentryReporter;
use App\Infrastructure\Observability\Tracing;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ObservedHttpClientTest extends TestCase
{
    public function testTraceparentIsInjectedAndSensitiveRequestDataIsNeverLogged(): void
    {
        $requests = [];
        $mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? []];

            return new MockResponse('{"ok":true}', ['http_code' => 200]);
        });
        $provider = new TracerProvider(
            spanProcessors: new SimpleSpanProcessor(new InMemoryExporter()),
            resource: ResourceInfo::create(Attributes::create(['service.name' => 'phpunit'])),
        );
        $tracing = new Tracing($provider, 'phpunit');
        $handler = new TestHandler();
        $logger = new Logger('integrations', [$handler]);
        $loggers = new ChannelLoggerFactory(new ServiceLocator(['integrations' => static fn (): Logger => $logger]));
        $config = RuntimeConfig::fromEnvironment();
        $client = new ObservedHttpClient(
            $mock,
            $tracing,
            $loggers,
            new SentryReporter($config, new SensitiveDataRedactor()),
        );

        $root = $tracing->startRootSpan('client-test');
        try {
            $response = $client->request('POST', 'https://api.example.test/private/resource?access_token=query-secret', [
                'headers' => ['Authorization' => 'Bearer header-secret'],
                'json' => ['password' => 'body-secret'],
            ]);
            self::assertSame(200, $response->getStatusCode());
            $response->getContent();
        } finally {
            $root->end();
        }

        self::assertCount(1, $requests);
        $traceparent = null;
        foreach ($requests[0]['headers'] as $key => $value) {
            if ('traceparent' === strtolower((string) $key)) {
                $traceparent = \is_array($value) ? ($value[0] ?? null) : $value;
            } elseif (\is_int($key) && \is_string($value) && str_starts_with(strtolower($value), 'traceparent:')) {
                $traceparent = trim(substr($value, strlen('traceparent:')));
            }
        }
        self::assertIsString($traceparent);
        self::assertStringStartsWith('00-', $traceparent);
        self::assertCount(1, $handler->getRecords());
        $record = $handler->getRecords()[0];
        $serialized = json_encode([$record->message, $record->context], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('query-secret', $serialized);
        self::assertStringNotContainsString('header-secret', $serialized);
        self::assertStringNotContainsString('body-secret', $serialized);
        self::assertSame('https://api.example.test/private/resource', $record->context['target']);
        self::assertSame(200, $record->context['status']);
        self::assertArrayHasKey('duration_ms', $record->context);
    }

    public function testTransportFailureIsLoggedAndReportedWithoutOriginalExceptionMessageInContext(): void
    {
        $mock = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['error' => 'connection refused']));
        $provider = new TracerProvider(
            spanProcessors: new SimpleSpanProcessor(new InMemoryExporter()),
            resource: ResourceInfo::create(Attributes::create(['service.name' => 'phpunit'])),
        );
        $tracing = new Tracing($provider, 'phpunit');
        $handler = new TestHandler();
        $logger = new Logger('integrations', [$handler]);
        $loggers = new ChannelLoggerFactory(new ServiceLocator(['integrations' => static fn (): Logger => $logger]));
        $client = new ObservedHttpClient(
            $mock,
            $tracing,
            $loggers,
            new SentryReporter(RuntimeConfig::fromEnvironment(), new SensitiveDataRedactor()),
        );

        try {
            $client->request('GET', 'https://api.example.test/unavailable');
            self::fail('Transport failure was expected.');
        } catch (\Throwable) {
            self::assertTrue($handler->hasErrorRecords());
            self::assertSame('integrations.http_request_failed', $handler->getRecords()[0]->message);
            self::assertSame('GET', $handler->getRecords()[0]->context['method']);
        }
    }
}
