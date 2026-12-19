<?php

declare(strict_types=1);

namespace App\Infrastructure\Runtime;

final readonly class OperationContext
{
    public function __construct(
        public string $kind,
        public string $requestId,
        public string $correlationId,
        public ?string $messageId = null,
        public ?string $jobId = null,
    ) {
    }
}
