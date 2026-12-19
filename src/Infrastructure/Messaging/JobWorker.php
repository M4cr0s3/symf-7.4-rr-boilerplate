<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Domain\Exception\InvalidMessageException;
use App\Domain\Message\MessageEnvelope;
use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Logging\SensitiveDataRedactor;
use App\Infrastructure\Observability\MetricsRecorder;
use App\Infrastructure\Observability\SentryReporter;
use App\Infrastructure\Observability\Tracing;
use App\Infrastructure\Runtime\OperationRuntime;
use OpenTelemetry\API\Trace\SpanKind;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Handles one RoadRunner job delivery. Transport ACK is always issued by this class
 * only after the business transaction/retry/DLQ transition has completed.
 */
final readonly class JobWorker
{
    public function __construct(
        private JobExecutor $executor,
        private ErrorClassifier $classifier,
        private MessagingConfig $queues,
        private ReliablePublisher $publisher,
        private DlqArchiver $dlqArchiver,
        private OperationRuntime $runtime,
        private ChannelLoggerFactory $loggers,
        private SentryReporter $sentry,
        private SensitiveDataRedactor $redactor,
        private Tracing $tracing,
        private MetricsRecorder $metrics,
    ) {
    }

    public function process(ReceivedTaskInterface $task): void
    {
        if (str_ends_with($task->getPipeline(), '.dlq') || str_ends_with($task->getQueue(), '.dlq')) {
            $this->archiveDeadLetter($task);

            return;
        }

        $payload = $task->getPayload();
        $headers = $this->flattenHeaders($task->getHeaders());
        $peek = $this->peekEnvelope($payload);
        $messageId = \is_string($peek['message_id'] ?? null) && MessageEnvelope::isUuid($peek['message_id'])
            ? $peek['message_id']
            : $task->getId();
        $correlationId = \is_string($peek['correlation_id'] ?? null) && MessageEnvelope::isUuid($peek['correlation_id'])
            ? $peek['correlation_id']
            : null;
        $pipeline = $task->getPipeline();

        $operation = $this->runtime->begin(
            kind: 'jobs',
            spanName: 'jobs.process',
            headers: $headers,
            correlationId: $correlationId,
            messageId: $messageId,
            jobId: $task->getId(),
            attributes: [
                'messaging.system' => 'rabbitmq',
                'messaging.destination.name' => $task->getQueue(),
                'messaging.operation.type' => 'process',
                'messaging.message.type' => $task->getName(),
            ],
            spanKind: SpanKind::KIND_CONSUMER,
        );
        $failure = null;
        $startedAt = hrtime(true);
        $this->log('rabbitmq', 'debug', 'rabbitmq.message_received', [
            'queue' => $pipeline,
            'message_type' => $task->getName(),
        ]);

        try {
            try {
                $definition = $this->queues->queue($pipeline);
            } catch (\InvalidArgumentException $error) {
                $failure = $error;
                $this->log('jobs', 'error', 'jobs.unknown_pipeline', ['exception' => $error, 'pipeline' => $pipeline]);
                throw $error;
            }

            try {
                $envelope = MessageEnvelope::fromJson($payload);
            } catch (InvalidMessageException $error) {
                $failure = $error;
                $this->reportHandlerFailure($pipeline, 'invalid_message', 1, $error);
                $this->deadLetterMalformed($task, $pipeline, $definition, $error);
                $task->ack();
                $this->log('jobs', 'error', 'jobs.dead_lettered', [
                    'queue' => $pipeline,
                    'attempts' => 1,
                    'failure_class' => 'invalid_message',
                ]);
                $this->metrics->increment('app_jobs_errors_total', [$pipeline, 'invalid_message']);
                $this->metrics->increment('app_jobs_processed_total', [$pipeline, 'dead']);
                $this->metrics->observe('app_jobs_duration_seconds', round((hrtime(true) - $startedAt) / 1_000_000_000, 6), [$pipeline, 'dead']);

                return;
            }

            $result = $this->executor->execute($envelope);
            $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

            if ($result->success) {
                $task->ack();
                $this->log('jobs', $result->duplicate ? 'debug' : 'info', $result->duplicate ? 'jobs.duplicate_skipped' : 'jobs.processed', [
                    'queue' => $pipeline,
                    'message_type' => $envelope->messageType,
                    'duration_ms' => $durationMs,
                    'duplicate' => $result->duplicate,
                ]);
                $outcome = $result->duplicate ? 'duplicate' : 'success';
                $this->metrics->increment('app_jobs_processed_total', [$pipeline, $outcome]);
                $this->metrics->observe('app_jobs_duration_seconds', $durationMs / 1000, [$pipeline, $outcome]);

                return;
            }

            $error = $result->error ?? new \RuntimeException('Job execution failed without an error.');
            $category = $result->category ?? $this->classifier->classify($error);
            $failure = $error;
            $attempt = $envelope->attempt();
            $this->reportHandlerFailure($pipeline, $envelope->messageType, $attempt, $error, $category);
            $this->metrics->increment('app_jobs_errors_total', [$pipeline, $category->value]);

            if (ErrorCategory::Permanent === $category || $attempt >= $definition->maxAttempts) {
                $this->sendToDeadLetter($task, $envelope, $definition, $attempt, $category, $error);
                $task->ack();
                $this->log('jobs', 'error', 'jobs.dead_lettered', [
                    'queue' => $pipeline,
                    'message_type' => $envelope->messageType,
                    'attempts' => $attempt,
                    'failure_class' => $category->value,
                ]);
                $this->metrics->increment('app_jobs_processed_total', [$pipeline, 'dead']);
                $this->metrics->observe('app_jobs_duration_seconds', $durationMs / 1000, [$pipeline, 'dead']);

                return;
            }

            $ttl = $this->scheduleRetry($envelope, $definition, $attempt);
            $task->ack();
            $this->log('jobs', 'info', 'jobs.retry_scheduled', [
                'queue' => $pipeline,
                'message_type' => $envelope->messageType,
                'attempts' => $attempt,
                'next_attempt' => $attempt + 1,
                'delay_seconds' => $ttl,
                'failure_class' => $category->value,
            ]);
            $this->metrics->increment('app_jobs_processed_total', [$pipeline, 'retry']);
            $this->metrics->observe('app_jobs_duration_seconds', $durationMs / 1000, [$pipeline, 'retry']);
            $this->metrics->increment('app_jobs_retries_total', [$pipeline]);
        } catch (\Throwable $error) {
            $failure = $error;
            $this->log('jobs', 'error', 'jobs.worker_failure', ['exception' => $error]);
            $this->sentry->report($error, ['component' => 'jobs'], ['pipeline' => $pipeline]);
            // Do not ACK or infinitely NACK. The process exits, RabbitMQ closes the
            // channel and redelivers the unacknowledged delivery to a new worker.
            throw $error;
        } finally {
            $this->runtime->finish($operation, $failure);
        }
    }

    private function scheduleRetry(MessageEnvelope $envelope, QueueDefinition $definition, int $attempt): int
    {
        $tier = min(max(0, $attempt - 1), \count($definition->retryDelaysSeconds) - 1);
        $lanes = $this->queues->retryLanes($definition, $tier);
        $ttl = $lanes[random_int(0, \count($lanes) - 1)];
        $retryEnvelope = $envelope->withHeaders([
            'attempt' => (string) ($attempt + 1),
            'pool' => $definition->poolName(),
        ]);
        $this->publisher->publish(
            $retryEnvelope,
            $definition->name,
            RabbitTopology::retryRoutingKey($definition->name, $ttl),
            $definition->poolName(),
        );

        return $ttl;
    }

    private function sendToDeadLetter(
        ReceivedTaskInterface $task,
        MessageEnvelope $envelope,
        QueueDefinition $definition,
        int $attempt,
        ErrorCategory $category,
        \Throwable $error,
    ): void {
        $dlqEnvelope = $envelope->withHeaders([
            'attempt' => (string) $attempt,
            'pool' => $definition->dlqPoolName(),
            'dlq_event_id' => Uuid::v4()->toRfc4122(),
            'dlq_original_queue' => $definition->name,
            'dlq_failure_class' => $category->value,
            'dlq_error' => mb_substr($this->redactor->redactText($error->getMessage()), 0, 1000),
            'dlq_attempts' => (string) $attempt,
        ]);
        $this->publisher->publish(
            $dlqEnvelope,
            $definition->dlqName(),
            $definition->dlqName(),
            $definition->dlqPoolName(),
        );
    }

    private function deadLetterMalformed(ReceivedTaskInterface $task, string $pipeline, QueueDefinition $definition, \Throwable $error): void
    {
        $taskMessageId = $task->getId();
        $messageId = MessageEnvelope::isUuid($taskMessageId) ? $taskMessageId : Uuid::v4()->toRfc4122();
        $correlationId = MessageEnvelope::isUuid($taskMessageId) ? $taskMessageId : Uuid::v4()->toRfc4122();
        $headers = $this->flattenHeaders($task->getHeaders());
        $headers += [
            'message_id' => $messageId,
            'message_type' => $task->getName(),
            'correlation_id' => $correlationId,
            'attempt' => '1',
            'pool' => $definition->dlqPoolName(),
            'dlq_event_id' => Uuid::v4()->toRfc4122(),
            'dlq_original_queue' => $pipeline,
            'dlq_failure_class' => 'invalid_message',
            'dlq_error' => mb_substr($this->redactor->redactText($error->getMessage()), 0, 1000),
            'dlq_attempts' => '1',
        ];

        $span = $this->tracing->startSpan('rabbitmq.publish', [
            'messaging.system' => 'rabbitmq',
            'messaging.operation.type' => 'publish',
            'messaging.destination.name' => MessagingConfig::EXCHANGE,
            'messaging.rabbitmq.destination.routing_key' => $definition->dlqName(),
            'messaging.message.type' => $task->getName(),
        ], SpanKind::KIND_PRODUCER);
        $spanError = null;
        try {
            $headers = $span->inject($headers);
            $this->publisher->publishRaw(
                $task->getPayload(),
                $definition->dlqName(),
                $task->getName(),
                $messageId,
                $correlationId,
                $headers,
                $definition->dlqName(),
                $definition->dlqPoolName(),
            );
        } catch (\Throwable $publishError) {
            $spanError = $publishError;
            throw $publishError;
        } finally {
            $span->end($spanError);
        }
    }

    private function archiveDeadLetter(ReceivedTaskInterface $task): void
    {
        $headers = $this->flattenHeaders($task->getHeaders());
        $peek = $this->peekEnvelope($task->getPayload());
        $correlationId = \is_string($peek['correlation_id'] ?? null) && MessageEnvelope::isUuid($peek['correlation_id'])
            ? $peek['correlation_id']
            : null;
        $operation = $this->runtime->begin(
            kind: 'jobs',
            spanName: 'jobs.archive_dead_letter',
            headers: $headers,
            correlationId: $correlationId,
            messageId: \is_string($peek['message_id'] ?? null) ? $peek['message_id'] : $task->getId(),
            jobId: $task->getId(),
            attributes: [
                'messaging.system' => 'rabbitmq',
                'messaging.destination.name' => $task->getQueue(),
                'messaging.operation.type' => 'process',
            ],
            spanKind: SpanKind::KIND_CONSUMER,
        );
        $failure = null;
        try {
            $this->dlqArchiver->archive($task);
            $task->ack();
        } catch (\Throwable $error) {
            $failure = $error;
            $this->log('jobs', 'error', 'jobs.dlq_archive_failed', ['exception' => $error]);
            $this->sentry->report($error, ['component' => 'jobs-dlq-archiver']);
            throw $error;
        } finally {
            $this->runtime->finish($operation, $failure);
        }
    }

    private function reportHandlerFailure(string $queue, string $messageType, int $attempt, \Throwable $error, ?ErrorCategory $category = null): void
    {
        $failureClass = null !== $category ? $category->value : 'invalid_message';
        $fields = [
            'queue' => $queue,
            'message_type' => $messageType,
            'attempt' => $attempt,
            'failure_class' => $failureClass,
            'exception' => $error,
        ];
        $this->log('jobs', 'warning', 'jobs.handler_failed', $fields);
        $this->sentry->report($error, [
            'component' => 'jobs',
            'message_type' => $messageType,
            'failure_class' => $failureClass,
        ], ['queue' => $queue, 'attempt' => $attempt]);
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

    /**
     * @return array<string, mixed>
     */
    private function peekEnvelope(string $payload): array
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);

            return \is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, array<int, string>> $headers
     *
     * @return array<string, string>
     */
    private function flattenHeaders(array $headers): array
    {
        $flat = [];
        foreach ($headers as $name => $values) {
            $flat[strtolower((string) $name)] = implode(', ', array_map('strval', $values));
        }

        return $flat;
    }
}
