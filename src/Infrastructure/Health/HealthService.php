<?php

declare(strict_types=1);

namespace App\Infrastructure\Health;

use App\Infrastructure\Config\RuntimeConfig;

/**
 * Liveness never checks external dependencies. Readiness is role-specific.
 */
final readonly class HealthService
{
    public function __construct(
        private DependencyHealthChecker $dependencies,
        private RuntimeConfig $config,
    ) {
    }

    /**
     * @return array{status: string, checks: list<array<string, mixed>>}
     */
    public function liveness(): array
    {
        $mainRole = $this->mainRole();
        if ('outbox' === $mainRole) {
            $checks = [$this->outboxHeartbeat()];
        } elseif ('http' === $mainRole || 'jobs' === $mainRole) {
            $checks = [$this->roadRunnerHealth($mainRole)];
        } else {
            $checks = [['name' => 'process', 'ok' => true, 'latency_ms' => 0.0, 'error' => null]];
        }

        return $this->report($checks);
    }

    /**
     * @return array{status: string, checks: list<array<string, mixed>>}
     */
    public function readiness(): array
    {
        $live = $this->liveness();
        $checks = $live['checks'];
        if ('ok' !== $live['status']) {
            return $this->report($checks);
        }

        $mainRole = $this->mainRole();
        $checks[] = $this->dependencies->mysql();
        // Redis is an optional, fail-open cache/dedup dependency in this skeleton.
        // Enable READINESS_REQUIRE_REDIS only when the application using the skeleton makes it mandatory.
        if ($this->config->readinessRequireRedis) {
            $checks[] = $this->dependencies->redis();
        }
        if ('http' !== $mainRole) {
            $checks[] = $this->dependencies->rabbitmq();
        }

        return $this->report($checks);
    }

    /**
     * @return array{status: string, checks: list<array<string, mixed>>}
     */
    public function dependencies(): array
    {
        $checks = [
            $this->dependencies->mysql(),
            $this->dependencies->redis(),
            $this->dependencies->rabbitmq(),
        ];

        return $this->report($checks);
    }

    private function mainRole(): string
    {
        $role = (string) ($_SERVER['APP_ROLE'] ?? 'cli');

        return 'management' === $role
            ? (string) ($_SERVER['APP_MAIN_ROLE'] ?? 'http')
            : $role;
    }

    /**
     * @return array{name: string, ok: bool, latency_ms: float, error: string|null}
     */
    private function outboxHeartbeat(): array
    {
        $startedAt = hrtime(true);
        $path = (string) (\getenv('OUTBOX_HEARTBEAT_FILE') ?: sys_get_temp_dir().'/outbox-heartbeat');
        $mtime = @filemtime($path);
        $maxAge = max(5, (int) ceil($this->config->outboxPollIntervalMs / 1000) * 5 + 2);
        $ok = false !== $mtime && (time() - $mtime) <= $maxAge;

        return [
            'name' => 'outbox_heartbeat',
            'ok' => $ok,
            'latency_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
            'error' => $ok ? null : 'HeartbeatMissingOrStale',
        ];
    }

    /**
     * @return array{name: string, ok: bool, latency_ms: float, error: string|null}
     */
    private function roadRunnerHealth(string $mainRole): array
    {
        $startedAt = hrtime(true);
        $url = \sprintf('http://127.0.0.1:9465/health?plugin=%s', $mainRole);
        $context = stream_context_create(['http' => ['timeout' => 1.5, 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $context);
        $statusLine = $http_response_header[0] ?? '';
        $ok = false !== $body && 1 === preg_match('#\s200\b#', $statusLine);

        return [
            'name' => $mainRole.'_worker',
            'ok' => $ok,
            'latency_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
            'error' => $ok ? null : 'RoadRunnerStatusUnavailable',
        ];
    }

    /**
     * @param list<array<string, mixed>> $checks
     *
     * @return array{status: string, checks: list<array<string, mixed>>}
     */
    private function report(array $checks): array
    {
        $ok = true;
        foreach ($checks as $check) {
            if (true !== ($check['ok'] ?? false)) {
                $ok = false;
                break;
            }
        }

        return ['status' => $ok ? 'ok' : 'unavailable', 'checks' => $checks];
    }
}
