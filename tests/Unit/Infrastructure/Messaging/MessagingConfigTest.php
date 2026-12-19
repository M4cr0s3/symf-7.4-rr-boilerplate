<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Messaging;

use App\Infrastructure\Messaging\MessagingConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class MessagingConfigTest extends TestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        if (null !== $this->file && is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testDefaultsAreOverriddenPerQueueAndRetryJitterUsesBoundedLanes(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'messaging-');
        file_put_contents($this->file, Yaml::dump([
            'defaults' => [
                'prefetch' => 10,
                'max_attempts' => 5,
                'retry_delays_seconds' => [5, 30],
                'jitter_ratio' => 0.2,
                'job_timeout_seconds' => 60,
                'idempotency_retention_days' => 90,
            ],
            'queues' => [
                'app.default' => [],
                'app.special' => ['prefetch' => 2, 'max_attempts' => 8, 'retry_delays_seconds' => [10]],
            ],
        ]));

        $config = new MessagingConfig($this->file);
        $default = $config->queue('app.default');
        $special = $config->queue('app.special');

        self::assertSame(10, $default->prefetch);
        self::assertSame(5, $default->maxAttempts);
        self::assertSame(2, $special->prefetch);
        self::assertSame(8, $special->maxAttempts);
        self::assertSame([4, 5, 6], $config->retryLanes($default, 0));
        self::assertSame([8, 10, 12], $config->retryLanes($special, 0));
        self::assertSame([4, 5, 6, 24, 30, 36], $config->allRetryTtls($default));
        self::assertSame('app.special.dlq', $special->dlqName());
        self::assertSame('work_app_special', $special->poolName());
        self::assertSame('dlq_app_special', $special->dlqPoolName());
        self::assertSame('queue_app_special', $special->rrWorkPipelineName());
        self::assertSame('queue_app_special_dlq', $special->rrDlqPipelineName());
    }

    public function testUnknownQueueIsRejected(): void
    {
        $config = new MessagingConfig(dirname(__DIR__, 4).'/config/messaging.yaml');
        $this->expectException(\InvalidArgumentException::class);
        $config->queue('missing.queue');
    }
}
