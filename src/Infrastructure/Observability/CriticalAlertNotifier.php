<?php

declare(strict_types=1);

namespace App\Infrastructure\Observability;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Matrix is used only for critical incidents. Delivery is best effort and isolated
 * from the operation that raised the alert.
 */
final class CriticalAlertNotifier
{
    private const LEVELS = [
        'debug' => 0, 'info' => 1, 'notice' => 2, 'warning' => 3,
        'error' => 4, 'critical' => 5, 'alert' => 6, 'emergency' => 7,
    ];

    /** @var array<string, array<string, mixed>> */
    private array $fallback = [];

    public function __construct(
        private readonly RuntimeConfig $config,
        private readonly HttpClientInterface $httpClient,
        private readonly ChannelLoggerFactory $loggers,
        #[Autowire(service: 'app.alerts.cache')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * Reports an incident. Repeated identical fingerprints are aggregated and
     * suppressed for the configured window.
     *
     * @param array<string, scalar|null> $context safe diagnostic fields
     */
    public function notify(string $level, string $fingerprint, string $message, array $context = []): bool
    {
        if (!$this->enabledFor($level)) {
            return false;
        }
        $key = 'alert.'.sha1($fingerprint);
        $state = $this->load($key) ?? ['open' => false, 'count' => 0, 'last_sent' => 0];
        $now = time();
        $state['open'] = true;
        $state['count'] = (int) ($state['count'] ?? 0) + 1;
        $state['last_seen'] = $now;

        if ($state['count'] < max(1, $this->config->matrixAlertThreshold)) {
            $this->save($key, $state);

            return false;
        }
        if (($state['last_sent'] ?? 0) > 0 && ($now - (int) $state['last_sent']) < $this->config->matrixRateLimitSeconds) {
            $this->save($key, $state);

            return false;
        }

        $occurrences = (int) $state['count'];
        $body = \sprintf('[%s] %s', strtoupper($level), $message);
        if ($occurrences > 1) {
            $body .= \sprintf("\nRepeated %d times since the previous notification.", $occurrences);
        }
        if ([] !== $context) {
            $parts = [];
            foreach ($context as $name => $value) {
                if (\is_scalar($value) || null === $value) {
                    $parts[] = $name.'='.(string) $value;
                }
            }
            if ([] !== $parts) {
                $body .= "\n".implode('; ', $parts);
            }
        }

        $sent = $this->send($body);
        $state['last_sent'] = $now;
        $state['count'] = 0;
        $this->save($key, $state);

        return $sent;
    }

    /**
     * Aggregated DLQ growth notices: many dead messages produce at most one message per window.
     */
    public function recordDlqGrowth(string $queue): bool
    {
        if (!$this->enabledFor('critical')) {
            return false;
        }
        $key = 'alert.'.sha1('dlq.growth.'.$queue);
        $state = $this->load($key) ?? ['open' => false, 'count' => 0, 'last_sent' => 0];
        $now = time();
        $state['open'] = true;
        $state['count'] = (int) ($state['count'] ?? 0) + 1;
        $state['last_seen'] = $now;
        $threshold = max(1, $this->config->matrixDlqGrowthThreshold);
        $window = max($this->config->matrixRateLimitSeconds, $this->config->matrixDedupWindowSeconds);

        if ($state['count'] < $threshold || (($state['last_sent'] ?? 0) > 0 && ($now - (int) $state['last_sent']) < $window)) {
            $this->save($key, $state);

            return false;
        }

        $body = \sprintf(
            '[CRITICAL] DLQ growth detected for %s: %d new dead-lettered message(s) since the previous notice.',
            $queue,
            $state['count'],
        );
        $sent = $this->send($body);
        $state['last_sent'] = $now;
        $state['count'] = 0;
        $this->save($key, $state);

        return $sent;
    }

    public function resolve(string $fingerprint, string $message): bool
    {
        if (!$this->enabledFor('critical')) {
            return false;
        }
        $key = 'alert.'.sha1($fingerprint);
        $state = $this->load($key);
        if (null === $state || true !== ($state['open'] ?? false)) {
            return false;
        }

        $sent = $this->send('[RECOVERED] '.$message);
        $state['open'] = false;
        $state['count'] = 0;
        $state['resolved_at'] = time();
        $this->save($key, $state);

        return $sent;
    }

    public function resolveDlq(string $queue): bool
    {
        $state = $this->load('alert.'.sha1('dlq.growth.'.$queue));
        if (null === $state || true !== ($state['open'] ?? false)) {
            return false;
        }

        return $this->resolve('dlq.growth.'.$queue, \sprintf('DLQ %s is drained; no dead messages remain in the registry.', $queue));
    }

    private function enabledFor(string $level): bool
    {
        if (!$this->config->matrixEnabled || '' === $this->config->matrixAccessToken || '' === $this->config->matrixRoomId) {
            return false;
        }

        return (self::LEVELS[$level] ?? 0) >= (self::LEVELS[$this->config->matrixNotifyLevel] ?? 5);
    }

    private function send(string $body): bool
    {
        try {
            $transactionId = Uuid::v4()->toRfc4122();
            $url = \sprintf(
                '%s/_matrix/client/v3/rooms/%s/send/m.room.message/%s',
                $this->config->matrixHomeserverUrl,
                rawurlencode($this->config->matrixRoomId),
                $transactionId,
            );
            $response = $this->httpClient->request('PUT', $url, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->config->matrixAccessToken,
                    'Accept' => 'application/json',
                ],
                'json' => ['msgtype' => 'm.text', 'body' => $body],
                'timeout' => $this->config->matrixHttpTimeout,
                'max_duration' => $this->config->matrixHttpTimeout + 1.0,
            ]);
            $status = $response->getStatusCode();
            $response->getContent(false);
            if ($status < 200 || $status >= 300) {
                throw new \RuntimeException(\sprintf('Matrix returned HTTP %d.', $status));
            }

            return true;
        } catch (\Throwable $error) {
            try {
                $this->loggers->get('integrations')->error('matrix.delivery_failed', ['exception' => $error]);
            } catch (\Throwable) {
            }

            return false;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function load(string $key): ?array
    {
        try {
            $item = $this->cache->getItem($key);
            if ($item->isHit()) {
                $value = $item->get();
                if (\is_array($value)) {
                    return $value;
                }
            }
        } catch (\Throwable) {
        }

        return $this->fallback[$key] ?? null;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function save(string $key, array $state): void
    {
        $this->fallback[$key] = $state;
        try {
            $item = $this->cache->getItem($key);
            $item->set($state);
            $item->expiresAfter($this->config->cacheAlertsTtl);
            $this->cache->save($item);
        } catch (\Throwable) {
            // Redis unavailability falls back to process-local suppression.
        }
    }
}
