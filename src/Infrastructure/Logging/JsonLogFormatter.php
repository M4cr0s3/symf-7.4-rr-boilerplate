<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\LogRecord;

/**
 * Emits one flat JSON object per line with stable top-level fields.
 */
final class JsonLogFormatter extends NormalizerFormatter implements FormatterInterface
{
    private const TOP_LEVEL_FIELDS = [
        'service', 'environment', 'release', 'role', 'request_id', 'correlation_id',
        'trace_id', 'span_id', 'message_id', 'job_id', 'duration_ms',
    ];

    public function __construct(private readonly SensitiveDataRedactor $redactor)
    {
        parent::__construct('Y-m-d\TH:i:s.uP');
    }

    public function format(LogRecord $record): string
    {
        $extra = $this->redactArray($record->extra);
        $context = $this->redactArray($record->context);

        $data = [
            'timestamp' => $record->datetime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'level' => strtolower($record->level->toPsrLogLevel()),
            'channel' => $record->channel,
            'message' => $this->redactor->redactText($record->message),
        ];

        foreach (self::TOP_LEVEL_FIELDS as $field) {
            if (isset($extra[$field])) {
                $data[$field] = $extra[$field];
                unset($extra[$field]);
            } elseif (isset($context[$field])) {
                $data[$field] = $context[$field];
                unset($context[$field]);
            }
        }

        $data['context'] = [] === $context ? new \stdClass() : $context;
        $data['extra'] = [] === $extra ? new \stdClass() : $extra;

        try {
            return json_encode(
                $data,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            )."\n";
        } catch (\JsonException) {
            return '{"timestamp":null,"level":"error","channel":"app","message":"log serialization failed"}'."\n";
        }
    }

    /**
     * @param list<LogRecord> $records
     */
    public function formatBatch(array $records): string
    {
        $output = '';
        foreach ($records as $record) {
            $output .= $this->format($record);
        }

        return $output;
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private function redactArray(array $values): array
    {
        $redacted = $this->redactor->redact($values);

        return \is_array($redacted) ? $redacted : [];
    }
}
