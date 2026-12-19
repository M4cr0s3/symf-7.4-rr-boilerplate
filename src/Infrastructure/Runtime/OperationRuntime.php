<?php

declare(strict_types=1);

namespace App\Infrastructure\Runtime;

use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\SentryReporter;
use App\Infrastructure\Observability\Tracing;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use OpenTelemetry\API\Trace\SpanKind;
use Symfony\Component\Uid\Uuid;

/**
 * Owns the per-operation context and enforces cleanup in long-lived workers.
 */
final class OperationRuntime
{
    public function __construct(
        private readonly OperationContextHolder $holder,
        private readonly Tracing $tracing,
        private readonly SentryReporter $sentry,
        private readonly ManagerRegistry $doctrine,
        private readonly ChannelLoggerFactory $loggers,
    ) {
    }

    /**
     * @param array<string, string>      $headers
     * @param array<string, scalar|null> $attributes
     * @param 0|1|2|3|4                  $spanKind
     */
    public function begin(
        string $kind,
        string $spanName,
        array $headers = [],
        ?string $correlationId = null,
        ?string $messageId = null,
        ?string $jobId = null,
        array $attributes = [],
        int $spanKind = SpanKind::KIND_SERVER,
    ): OperationHandle {
        if (null !== $this->holder->get()) {
            throw new \LogicException('An operation is already active in this worker.');
        }

        $correlationId ??= $this->validUuid($headers['x-correlation-id'] ?? null)
            ? strtolower($headers['x-correlation-id'])
            : Uuid::v7()->toRfc4122();
        $context = new OperationContext(
            kind: $kind,
            requestId: Uuid::v7()->toRfc4122(),
            correlationId: $correlationId,
            messageId: $messageId,
            jobId: $jobId,
        );

        $this->holder->set($context);
        try {
            $this->sentry->beginOperation($context);
            $trace = $this->tracing->startRootSpan(
                $spanName,
                $headers,
                array_replace($attributes, [
                    'app.operation' => $kind,
                    'request_id' => $context->requestId,
                    'correlation_id' => $context->correlationId,
                ]),
                $spanKind,
            );
        } catch (\Throwable $error) {
            // Without a handle the caller cannot call finish(); release the
            // partially initialized operation here so the worker keeps serving.
            try {
                $this->sentry->endOperation();
            } catch (\Throwable) {
            }
            $this->holder->clear();

            throw $error;
        }

        return new OperationHandle($context, $trace);
    }

    public function finish(OperationHandle $handle, ?\Throwable $error = null): void
    {
        if ($handle->isFinished()) {
            return;
        }
        $handle->markFinished();

        try {
            try {
                $handle->trace->end($error);
            } catch (\Throwable) {
                // Observability shutdown must not mask the operation result.
            }
            try {
                $this->sentry->endOperation();
            } catch (\Throwable) {
            }
            $this->resetDoctrine();
        } finally {
            $this->holder->clear();
        }
    }

    private function resetDoctrine(): void
    {
        try {
            $manager = $this->doctrine->getManager();
            if ($manager instanceof EntityManagerInterface) {
                $connection = $manager->getConnection();
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                $manager->clear();
            }
            $this->doctrine->resetManager();
        } catch (\Throwable $error) {
            try {
                $this->loggers->get('app')->error('runtime.doctrine_reset_failed', [
                    'exception' => $error,
                ]);
            } catch (\Throwable) {
            }
        }
        // Keep the DBAL connection open: closing it after every operation would
        // force a new TCP + auth handshake (and a new MySQL backend) per request
        // in a long-lived RoadRunner worker. Entity state is already isolated by
        // clear()/resetManager(); a broken connection reconnects lazily.
    }

    private function validUuid(?string $value): bool
    {
        return null !== $value && 1 === preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value,
        );
    }
}
