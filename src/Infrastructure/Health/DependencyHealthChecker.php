<?php

declare(strict_types=1);

namespace App\Infrastructure\Health;

use App\Infrastructure\Messaging\AmqpConnectionFactory;
use Doctrine\DBAL\Connection;
use Predis\ClientInterface;

final readonly class DependencyHealthChecker
{
    public function __construct(
        private Connection $database,
        private ClientInterface $redis,
        private AmqpConnectionFactory $amqp,
    ) {
    }

    /**
     * @return array{name: string, ok: bool, latency_ms: float, error: string|null}
     */
    public function mysql(): array
    {
        return $this->measure('mysql', function (): void {
            try {
                $this->database->fetchOne('SELECT 1');
            } catch (\Throwable $exception) {
                try {
                    $this->database->close();
                } catch (\Throwable) {
                }
                throw $exception;
            }
        });
    }

    /**
     * @return array{name: string, ok: bool, latency_ms: float, error: string|null}
     */
    public function redis(): array
    {
        return $this->measure('redis', function (): void {
            $response = $this->redis->ping();
            if ('PONG' !== (string) $response) {
                throw new \RuntimeException('Unexpected PING response.');
            }
        });
    }

    /**
     * @return array{name: string, ok: bool, latency_ms: float, error: string|null}
     */
    public function rabbitmq(): array
    {
        return $this->measure('rabbitmq', function (): void {
            $connection = $this->amqp->connect(1.5, 'healthcheck');
            try {
                $connection->channel()->close();
            } finally {
                $connection->close();
            }
        });
    }

    /**
     * @param callable(): void $probe
     *
     * @return array{name: string, ok: bool, latency_ms: float, error: string|null}
     */
    private function measure(string $name, callable $probe): array
    {
        $startedAt = hrtime(true);
        $error = null;
        try {
            $probe();
        } catch (\Throwable $exception) {
            // Internal diagnostics expose only the safe exception class, never DSNs or messages.
            $error = $exception::class;
        }

        return [
            'name' => $name,
            'ok' => null === $error,
            'latency_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
            'error' => $error,
        ];
    }
}
