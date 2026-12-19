<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

/**
 * Defense-in-depth redaction applied before a log record is serialized.
 *
 * Callers must still avoid placing secrets and full payloads into log context.
 */
final class SensitiveDataRedactor
{
    private const SENSITIVE_KEY_PATTERN = '/(?:pass(?:word|wd)?|secret|token|authorization|cookie|set-cookie|api[_-]?key|access[_-]?key|private[_-]?key|dsn|credentials?|payload|body|password[_-]?hash)$/i';

    public function redact(mixed $value, ?string $key = null): mixed
    {
        if (null !== $key && 1 === preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
            return '<redacted>';
        }

        if ($value instanceof \Throwable) {
            return [
                'class' => $value::class,
                'message' => $this->redactText($value->getMessage()),
                'code' => $value->getCode(),
            ];
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        if (\is_array($value)) {
            $result = [];
            foreach ($value as $itemKey => $itemValue) {
                $result[$itemKey] = $this->redact($itemValue, \is_string($itemKey) ? $itemKey : null);
            }

            return $result;
        }

        if (\is_string($value)) {
            return $this->redactText($value);
        }

        if (\is_object($value)) {
            if ($value instanceof \Stringable) {
                return $this->redactText((string) $value);
            }

            return ['object' => $value::class];
        }

        if (\is_resource($value)) {
            return ['resource' => get_resource_type($value)];
        }

        return $value;
    }

    public function redactText(string $text): string
    {
        $text = (string) preg_replace('#([a-z][a-z0-9+.-]*://[^/\s:@]+):[^@\s/]+@#i', '$1:<redacted>@', $text);
        $text = (string) preg_replace('/\b(Bearer)\s+[A-Za-z0-9._~+\/-]+=*/i', '$1 <redacted>', $text);
        $text = (string) preg_replace(
            '/\b(password|passwd|secret|token|api[_-]?key|authorization)\b(\s*[=:]\s*)([^\s&,;"\']+)/i',
            '$1$2<redacted>',
            $text,
        );

        return $text;
    }
}
