<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

final readonly class RedactionProcessor implements ProcessorInterface
{
    public function __construct(private SensitiveDataRedactor $redactor)
    {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $context = $this->redactor->redact($record->context);
        $extra = $this->redactor->redact($record->extra);

        return $record->with(
            message: $this->redactor->redactText($record->message),
            context: \is_array($context) ? $context : [],
            extra: \is_array($extra) ? $extra : [],
        );
    }
}
