<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Infrastructure\Clock\Clock;
use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Database\OutboxRecord;
use App\Infrastructure\Database\OutboxRepository;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Logging\SensitiveDataRedactor;
use App\Infrastructure\Observability\CriticalAlertNotifier;
use App\Infrastructure\Observability\SentryReporter;
use App\Infrastructure\Observability\Tracing;
use App\Infrastructure\Runtime\OperationRuntime;
use OpenTelemetry\API\Trace\SpanKind;
use Symfony\Component\Uid\Uuid;

final class OutboxPublisher
{
    private readonly string $publisherId;

    private bool $stop = false;

    public function __construct(
        private readonly OutboxRepository $outbox,
        private readonly ReliablePublisher $publisher,
        private readonly MessagingConfig $queues,
        private readonly RuntimeConfig $config,
        private readonly Clock $clock,
        private readonly ChannelLoggerFactory $loggers,
        private readonly SentryReporter $sentry,
        private readonly OperationRuntime $runtime,
        private readonly SensitiveDataRedactor $redactor,
        private readonly Tracing $tracing,
        private readonly CriticalAlertNotifier $alerts,
    ) {
        $this->publisherId = \sprintf(
            '%s:%d:%s',
            gethostname() ?: 'unknown-host',
            getmypid() ?: 0,
            Uuid::v4()->toRfc4122(),
        );
    }

    /**
     * @return int Number of claimed records handled in this batch
     */
    public function publishBatch(): int
    {
        $records = $this->pollBatch();

        foreach ($records as $record) {
            $this->publishRecord($record);
        }

        return \count($records);
    }

    /**
     * Recovers expired leases and claims the next batch under one root span so that
     * the queries of a single poll tick are grouped into one trace.
     *
     * @return list<OutboxRecord>
     */
    private function pollBatch(): array
    {
        $span = $this->tracing->startRootSpan('outbox.poll', [], [
            'app.operation' => 'outbox',
            'outbox.batch_size' => $this->config->outboxBatchSize,
        ]);
        $error = null;

        try {
            $now = $this->clock->now();
            $recovery = $this->outbox->recoverExpiredLeases($now, $this->config->outboxMaxAttempts);
            if ($recovery['requeued'] > 0 || $recovery['failed'] > 0) {
                $this->log('outbox', 'warning', 'outbox.lease_recovered', $recovery);
                if ($recovery['failed'] > 0) {
                    $this->alerts->notify(
                        'critical',
                        'outbox.lease_exhausted',
                        'Outbox records exhausted retries after expired leases.',
                        ['failed' => $recovery['failed']],
                    );
                }
            }

            return $this->outbox->claimBatch(
                $this->config->outboxBatchSize,
                $this->publisherId,
                $this->config->outboxLeaseSeconds,
                $now,
            );
        } catch (\Throwable $exception) {
            $error = $exception;

            throw $exception;
        } finally {
            $span->end($error);
        }
    }

    /**
     * Runs the standalone publisher process. This is not a Jobs consumer.
     */
    public function run(bool $once = false): int
    {
        $this->heartbeat();
        if ($once) {
            return $this->publishBatch();
        }

        $this->installSignalHandlers();
        $handled = 0;
        $memoryLimit = max(32, (int) (\getenv('OUTBOX_MEMORY_LIMIT_MB') ?: 128)) * 1024 * 1024;

        try {
            while (!$this->stop) {
                $this->heartbeat();
                try {
                    $count = $this->publishBatch();
                    $handled += $count;
                } catch (\Throwable $error) {
                    $this->log('outbox', 'error', 'outbox.loop_failed', ['exception' => $error]);
                    $this->sentry->report($error, ['component' => 'outbox']);
                    $count = 0;
                }

                if (0 === $count) {
                    usleep(max(1, $this->config->outboxPollIntervalMs) * 1000);
                }
                if (memory_get_usage(true) >= $memoryLimit) {
                    $this->log('outbox', 'warning', 'outbox.memory_limit_restart', ['memory_bytes' => memory_get_usage(true)]);
                    break;
                }
            }
        } finally {
            $this->publisher->disconnect();
            try {
                $this->tracing->forceFlush();
                $this->tracing->shutdown();
            } catch (\Throwable) {
            }
            $this->log('outbox', 'info', 'outbox.stopped', ['handled' => $handled]);
        }

        return $handled;
    }

    public function stop(): void
    {
        $this->stop = true;
    }

    private function publishRecord(OutboxRecord $record): void
    {
        $operation = $this->runtime->begin(
            kind: 'outbox',
            spanName: 'outbox.publish',
            headers: $record->headers,
            correlationId: $record->correlationId(),
            messageId: $record->messageId,
            attributes: [
                'messaging.destination.name' => $record->queueName,
                'messaging.message.type' => $record->messageType,
                'outbox.attempt' => $record->attempts,
            ],
            spanKind: SpanKind::KIND_PRODUCER,
        );

        $failure = null;
        $published = false;
        $startedAt = hrtime(true);

        try {
            $this->publisher->publish(
                $record->toEnvelope(),
                $record->queueName,
                $record->queueName,
                $this->queues->queue($record->queueName)->poolName(),
            );
            $published = true;

            try {
                $marked = $this->outbox->markPublished($record->id, $this->publisherId, $this->clock->now());
                if ($marked) {
                    $this->log('outbox', 'info', 'outbox.published', [
                        'queue' => $record->queueName,
                        'message_type' => $record->messageType,
                        'attempts' => $record->attempts,
                        'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
                    ]);
                } else {
                    $this->log('outbox', 'warning', 'outbox.lease_lost_before_mark', [
                        'queue' => $record->queueName,
                        'message_type' => $record->messageType,
                    ]);
                }
            } catch (\Throwable $markError) {
                // The broker has accepted the message, but MySQL could not be updated.
                // Lease recovery will publish it again; consumers are idempotent.
                $failure = $markError;
                $this->log('outbox', 'error', 'outbox.mark_published_failed', [
                    'queue' => $record->queueName,
                    'exception' => $markError,
                ]);
                $this->sentry->report($markError, ['component' => 'outbox'], [
                    'queue' => $record->queueName,
                    'stage' => 'mark_published',
                ]);
            }
        } catch (\Throwable $publishError) {
            $failure = $publishError;
            $errorText = $this->redactor->redactText($publishError->getMessage());
            $this->log('outbox', 'warning', 'outbox.publish_failed', [
                'queue' => $record->queueName,
                'message_type' => $record->messageType,
                'attempts' => $record->attempts,
                'exception' => $publishError,
            ]);

            try {
                $terminal = $this->outbox->markFailedAttempt(
                    $record,
                    $this->publisherId,
                    $errorText,
                    $this->config->outboxMaxAttempts,
                    $this->clock->now(),
                    $this->config->outboxBackoffBaseMs,
                    $this->config->outboxBackoffMaxMs,
                );
                if ($terminal) {
                    $this->log('outbox', 'critical', 'outbox.failed', [
                        'queue' => $record->queueName,
                        'message_type' => $record->messageType,
                        'attempts' => $record->attempts,
                        'error' => $errorText,
                    ]);
                    $this->alerts->notify(
                        'critical',
                        'outbox.failed.'.$record->queueName,
                        \sprintf('Outbox publication exhausted retries for queue %s.', $record->queueName),
                        ['queue' => $record->queueName, 'message_type' => $record->messageType, 'attempts' => $record->attempts],
                    );
                }
            } catch (\Throwable $markError) {
                // Leave the row processing; lease recovery owns the next attempt.
                $this->log('outbox', 'error', 'outbox.mark_failed_attempt_failed', ['exception' => $markError]);
            }

            $this->sentry->report($publishError, ['component' => 'outbox'], [
                'queue' => $record->queueName,
                'message_type' => $record->messageType,
                'attempt' => $record->attempts,
            ]);
        } finally {
            $this->runtime->finish($operation, $failure);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $channel, string $level, string $message, array $context): void
    {
        try {
            $this->loggers->get($channel)->log($level, $message, $context);
        } catch (\Throwable) {
        }
    }

    private function heartbeat(): void
    {
        $path = (string) (\getenv('OUTBOX_HEARTBEAT_FILE') ?: sys_get_temp_dir().'/outbox-heartbeat');
        @touch($path);
    }

    private function installSignalHandlers(): void
    {
        if (!\function_exists('pcntl_async_signals')) {
            return;
        }
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, fn (): bool => $this->stop = true);
        }
    }
}
