<?php

declare(strict_types=1);

namespace App\Http\Exception;

final class ApiProblemException extends \RuntimeException
{
    /**
     * @param list<array<string, mixed>> $details
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly string $errorCode,
        public readonly string $publicMessage,
        public readonly array $details = [],
    ) {
        parent::__construct($publicMessage, $statusCode);
    }
}
