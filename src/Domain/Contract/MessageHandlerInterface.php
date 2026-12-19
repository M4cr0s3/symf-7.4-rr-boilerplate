<?php

declare(strict_types=1);

namespace App\Domain\Contract;

use App\Domain\Message\MessageEnvelope;

interface MessageHandlerInterface
{
    public function supports(string $messageType): bool;

    /**
     * Runs inside the MySQL transaction that also records processed_messages.
     * Throw TemporaryException for retryable and PermanentException for terminal failures.
     */
    public function handle(MessageEnvelope $envelope): void;
}
