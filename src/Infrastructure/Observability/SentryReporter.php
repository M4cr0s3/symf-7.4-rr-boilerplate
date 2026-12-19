<?php

declare(strict_types=1);

namespace App\Infrastructure\Observability;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\SensitiveDataRedactor;
use App\Infrastructure\Runtime\OperationContext;
use OpenTelemetry\API\Trace\Span;
use Sentry\Severity;
use Sentry\State\Scope;

/**
 * Sentry integration independent from Monolog handlers.
 */
final class SentryReporter
{
    private readonly bool $enabled;

    private int $scopeDepth = 0;

    public function __construct(
        RuntimeConfig $config,
        private readonly SensitiveDataRedactor $redactor,
    ) {
        $this->enabled = '' !== trim($config->sentryDsn);

        if ($this->enabled) {
            \Sentry\init([
                'dsn' => $config->sentryDsn,
                'environment' => $config->sentryEnvironment,
                'release' => $config->releaseVersion,
                'traces_sample_rate' => $config->sentryTracesSampleRate,
                'send_default_pii' => false,
                'attach_stacktrace' => false,
            ]);
        }
    }

    public function beginOperation(OperationContext $context): void
    {
        if (!$this->enabled) {
            return;
        }

        $hub = \Sentry\SentrySdk::getCurrentHub();
        $hub->pushScope();
        ++$this->scopeDepth;
        $hub->configureScope(static function (Scope $scope) use ($context): void {
            $scope->setTags([
                'operation' => $context->kind,
                'request_id' => $context->requestId,
                'correlation_id' => $context->correlationId,
            ]);
            if (null !== $context->messageId) {
                $scope->setTag('message_id', $context->messageId);
            }
            if (null !== $context->jobId) {
                $scope->setTag('job_id', $context->jobId);
            }
        });
    }

    public function endOperation(): void
    {
        if (!$this->enabled) {
            return;
        }

        $hub = \Sentry\SentrySdk::getCurrentHub();
        while ($this->scopeDepth > 0) {
            $hub->popScope();
            --$this->scopeDepth;
        }
    }

    /**
     * @param array<string, string> $tags
     * @param array<string, mixed>  $extra
     */
    public function report(\Throwable $error, array $tags = [], array $extra = []): void
    {
        if (!$this->enabled) {
            return;
        }

        try {
            $hub = \Sentry\SentrySdk::getCurrentHub();
            $hub->withScope(function (Scope $scope) use ($error, $tags, $extra): void {
                $scope->setLevel(Severity::error());
                $spanContext = Span::getCurrent()->getContext();
                if ($spanContext->isValid()) {
                    $tags['trace_id'] = $spanContext->getTraceId();
                    $tags['span_id'] = $spanContext->getSpanId();
                    $scope->setContext('otel', [
                        'trace_id' => $spanContext->getTraceId(),
                        'span_id' => $spanContext->getSpanId(),
                    ]);
                }
                if ([] !== $tags) {
                    $scope->setTags($tags);
                }
                if ([] !== $extra) {
                    $redacted = $this->redactor->redact($extra);
                    if (\is_array($redacted)) {
                        $scope->setExtras($redacted);
                    }
                }
                $scope->setFingerprint([$error::class, $error->getFile().':'.$error->getLine()]);
                \Sentry\captureException($error);
            });
            \Sentry\SentrySdk::flush();
        } catch (\Throwable) {
            // Error tracking must never break the business operation.
        }
    }
}
