<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

final readonly class JobExecutionResult
{
    private function __construct(
        public bool $success,
        public bool $duplicate,
        public ?ErrorCategory $category,
        public ?\Throwable $error,
    ) {
    }

    public static function success(bool $duplicate = false): self
    {
        return new self(true, $duplicate, null, null);
    }

    public static function failure(ErrorCategory $category, \Throwable $error): self
    {
        return new self(false, false, $category, $error);
    }
}
