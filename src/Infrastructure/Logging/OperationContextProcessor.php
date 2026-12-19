<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Runtime\OperationContextHolder;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use OpenTelemetry\API\Trace\Span;

final readonly class OperationContextProcessor implements ProcessorInterface
{
    public function __construct(
        private OperationContextHolder $holder,
        private RuntimeConfig $config,
    ) {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $extra = [
            'service' => $this->config->serviceName,
            'environment' => $this->config->environment,
            'release' => $this->config->releaseVersion,
            'role' => (string) ($_SERVER['APP_ROLE'] ?? 'cli'),
        ];

        $context = $this->holder->get();
        if (null !== $context) {
            $extra += [
                'request_id' => $context->requestId,
                'correlation_id' => $context->correlationId,
                'operation' => $context->kind,
            ];
            if (null !== $context->messageId) {
                $extra['message_id'] = $context->messageId;
            }
            if (null !== $context->jobId) {
                $extra['job_id'] = $context->jobId;
            }
        }

        $spanContext = Span::getCurrent()->getContext();
        if ($spanContext->isValid()) {
            $extra['trace_id'] = $spanContext->getTraceId();
            $extra['span_id'] = $spanContext->getSpanId();
        }

        return $record->with(extra: array_replace($record->extra, $extra));
    }
}
