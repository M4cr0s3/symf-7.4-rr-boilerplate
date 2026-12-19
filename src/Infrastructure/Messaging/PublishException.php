<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

final class PublishException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $ambiguous = true,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
