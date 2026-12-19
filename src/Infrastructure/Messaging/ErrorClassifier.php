<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Domain\Exception\InvalidMessageException;
use App\Domain\Exception\PermanentException;
use App\Domain\Exception\TemporaryException;

final class ErrorClassifier
{
    public function classify(\Throwable $error): ErrorCategory
    {
        return match (true) {
            $error instanceof PermanentException, $error instanceof InvalidMessageException => ErrorCategory::Permanent,
            $error instanceof TemporaryException => ErrorCategory::Transient,
            default => ErrorCategory::Unknown,
        };
    }
}
