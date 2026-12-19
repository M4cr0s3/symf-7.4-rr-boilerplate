<?php

declare(strict_types=1);

namespace App\Infrastructure\Runtime;

use App\Infrastructure\Observability\SpanHandle;

final class OperationHandle
{
    private bool $finished = false;

    public function __construct(
        public readonly OperationContext $context,
        public readonly SpanHandle $trace,
    ) {
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    public function markFinished(): void
    {
        $this->finished = true;
    }
}
