<?php

declare(strict_types=1);

namespace App\Infrastructure\Runtime;

final class OperationContextHolder
{
    private ?OperationContext $current = null;

    public function set(?OperationContext $context): void
    {
        $this->current = $context;
    }

    public function get(): ?OperationContext
    {
        return $this->current;
    }

    public function clear(): void
    {
        $this->current = null;
    }
}
