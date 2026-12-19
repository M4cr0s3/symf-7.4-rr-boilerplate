<?php

declare(strict_types=1);

namespace App\Infrastructure\Observability;

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Logging\SensitiveDataRedactor;

/**
 * Optional local-only diagnostic bridge to Buggregator Trap.
 * Never active in production and never receives unredacted values.
 */
final readonly class DebugTrap
{
    public function __construct(
        private RuntimeConfig $config,
        private SensitiveDataRedactor $redactor,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->config->trapEnabled
            && 'prod' !== $this->config->environment
            && \function_exists('trap');
    }

    public function dump(mixed $value, string $label = 'debug'): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        $safe = $this->redactor->redact($value);
        try {
            \trap(['label' => $label, 'data' => $safe]);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
