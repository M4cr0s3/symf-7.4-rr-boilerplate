<?php

declare(strict_types=1);

namespace App\Infrastructure\Redis;

use App\Application\DTO\ExampleView;
use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\Tracing;
use OpenTelemetry\API\Trace\SpanKind;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Explicit cache-aside wrapper. Cache failures never fail the source-of-truth read.
 */
final readonly class ExampleCache
{
    public function __construct(
        #[Autowire(service: 'app.examples.cache')]
        private CacheItemPoolInterface $pool,
        private Tracing $tracing,
        private ChannelLoggerFactory $loggers,
        private RuntimeConfig $config,
    ) {
    }

    public function get(string $id): ?ExampleView
    {
        $result = $this->run('get', $id, fn (): mixed => $this->pool->getItem($this->key($id)));
        if (null === $result || !$result->isHit()) {
            return null;
        }

        $value = $result->get();

        return \is_array($value) ? ExampleView::fromArray($value) : null;
    }

    public function put(ExampleView $view): void
    {
        $this->run('put', $view->id, function () use ($view): void {
            $item = $this->pool->getItem($this->key($view->id));
            $item->set($view->toArray());
            $this->pool->save($item);
        });
    }

    public function delete(string $id): void
    {
        $this->run('delete', $id, fn (): mixed => $this->pool->deleteItem($this->key($id)));
    }

    /**
     * @param callable(): mixed $operationCallback
     */
    private function run(string $operation, string $id, callable $operationCallback): mixed
    {
        $span = $this->tracing->startSpan('cache.'.$operation, [
            'cache.system' => 'redis',
            'cache.operation' => $operation,
        ], SpanKind::KIND_CLIENT);
        $startedAt = hrtime(true);
        $error = null;
        $result = null;

        try {
            $result = $operationCallback();

            return $result;
        } catch (\Throwable $exception) {
            $error = $exception;

            return null;
        } finally {
            $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
            $context = [
                'duration_ms' => $durationMs,
                'cache_operation' => $operation,
                // A key suffix is an example identifier, not a secrets-bearing cache key.
                'cache_key' => 'example-'.$id,
            ];
            try {
                $logger = $this->loggers->get('redis');
                if (null !== $error) {
                    $context['exception'] = $error;
                    $logger->warning('redis.operation_failed', $context);
                } elseif ($durationMs >= $this->config->slowRedisMs) {
                    $logger->warning('redis.slow_operation', $context);
                } elseif ($this->config->redisLoggingEnabled) {
                    $logger->debug('redis.operation', $context);
                }
            } catch (\Throwable) {
                // Logging is best effort.
            }
            $span->end($error);
        }
    }

    private function key(string $id): string
    {
        // PSR-6 reserves "{}()/\@" and ":"; a dash is safe and the UUID is already unique.
        return 'example-'.$id;
    }
}
