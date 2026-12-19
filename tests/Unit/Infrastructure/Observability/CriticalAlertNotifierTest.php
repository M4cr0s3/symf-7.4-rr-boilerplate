<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Observability;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\CriticalAlertNotifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CriticalAlertNotifierTest extends TestCase
{
    public function testCriticalIncidentIsSentOnceSuppressedAndRecovered(): void
    {
        $requests = [];
        $notifier = $this->notifier($requests);

        self::assertFalse($notifier->notify('warning', 'unknown-state', 'Below configured critical threshold.'));
        self::assertTrue($notifier->notify('critical', 'redis.down', 'Redis is unavailable.', ['component' => 'redis']));
        self::assertCount(1, $requests);
        self::assertSame('PUT', $requests[0]['method']);
        self::assertStringContainsString('/rooms/'.rawurlencode('!room:example.test').'/send/m.room.message/', $requests[0]['url']);
        self::assertStringContainsString('[CRITICAL] Redis is unavailable.', $requests[0]['body']);
        self::assertStringNotContainsString('Bearer', $requests[0]['body']);

        self::assertFalse($notifier->notify('critical', 'redis.down', 'Redis is unavailable.'));
        self::assertCount(1, $requests);

        self::assertTrue($notifier->resolve('redis.down', 'Redis is reachable again.'));
        self::assertCount(2, $requests);
        self::assertStringContainsString('[RECOVERED] Redis is reachable again.', $requests[1]['body']);
        self::assertFalse($notifier->resolve('redis.down', 'No-op recovery.'));
        self::assertCount(2, $requests);
    }

    public function testIdenticalIncidentsAreAggregatedUntilThreshold(): void
    {
        $requests = [];
        $notifier = $this->notifier($requests, ['MATRIX_ALERT_THRESHOLD' => '2']);

        self::assertFalse($notifier->notify('critical', 'db.down', 'Database is unavailable.'));
        self::assertCount(0, $requests);
        self::assertTrue($notifier->notify('critical', 'db.down', 'Database is unavailable.'));
        self::assertCount(1, $requests);
        self::assertStringContainsString('Repeated 2 times', $requests[0]['body']);
        self::assertFalse($notifier->notify('critical', 'db.down', 'Database is unavailable.'));
        self::assertCount(1, $requests);
    }

    public function testDlqGrowthIsAggregatedAndRecoveryIsSentAfterDrain(): void
    {
        $requests = [];
        $notifier = $this->notifier($requests, ['MATRIX_DLQ_GROWTH_THRESHOLD' => '2']);

        self::assertFalse($notifier->recordDlqGrowth('app.processing'));
        self::assertCount(0, $requests);
        self::assertTrue($notifier->recordDlqGrowth('app.processing'));
        self::assertCount(1, $requests);
        self::assertStringContainsString('DLQ growth detected for app.processing: 2 new dead-lettered message(s)', $requests[0]['body']);
        self::assertFalse($notifier->recordDlqGrowth('app.processing'));
        self::assertCount(1, $requests);

        self::assertTrue($notifier->resolveDlq('app.processing'));
        self::assertCount(2, $requests);
        self::assertStringContainsString('[RECOVERED]', $requests[1]['body']);
        self::assertFalse($notifier->resolveDlq('app.processing'));
    }

    public function testMatrixFailureIsSwallowed(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('failure', ['http_code' => 503]));
        $requests = [];
        $notifier = $this->notifier($requests, [], $client);

        self::assertFalse($notifier->notify('critical', 'matrix.down', 'Matrix is having a bad day.'));
    }

    /**
     * @param list<array{method: string, url: string, body: string}> $requests
     * @param array<string, string>                                  $overrides
     */
    private function notifier(array &$requests, array $overrides = [], ?MockHttpClient $client = null): CriticalAlertNotifier
    {
        $variables = array_replace([
            'MATRIX_ENABLED' => 'true',
            'MATRIX_HOMESERVER_URL' => 'https://matrix.example.test',
            'MATRIX_ROOM_ID' => '!room:example.test',
            'MATRIX_ACCESS_TOKEN' => 'unit-test-token',
            'MATRIX_NOTIFY_LEVEL' => 'critical',
            'MATRIX_RATE_LIMIT_SECONDS' => '3600',
            'MATRIX_DEDUP_WINDOW_SECONDS' => '300',
            'MATRIX_ALERT_THRESHOLD' => '1',
            'MATRIX_DLQ_GROWTH_THRESHOLD' => '2',
        ], $overrides);

        $previous = [];
        foreach ($variables as $key => $value) {
            $previous[$key] = $_SERVER[$key] ?? null;
            $_SERVER[$key] = $_ENV[$key] = $value;
        }

        try {
            $config = RuntimeConfig::fromEnvironment();
        } finally {
            foreach ($previous as $key => $value) {
                if (null === $value) {
                    unset($_SERVER[$key], $_ENV[$key]);
                } else {
                    $_SERVER[$key] = $_ENV[$key] = $value;
                }
            }
        }

        if (null === $client) {
            $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $body = $options['body'] ?? '';
                if ($body instanceof \Closure) {
                    $body = '';
                }
                $requests[] = [
                    'method' => $method,
                    'url' => $url,
                    'body' => \is_string($body) ? $body : '',
                ];

                return new MockResponse('{}', ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
            });
        }

        $loggers = new ChannelLoggerFactory(new ServiceLocator([
            'integrations' => static fn (): NullLogger => new NullLogger(),
        ]));

        return new CriticalAlertNotifier($config, $client, $loggers, new ArrayAdapter());
    }
}
