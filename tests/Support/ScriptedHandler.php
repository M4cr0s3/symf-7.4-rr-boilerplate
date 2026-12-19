<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Domain\Contract\MessageHandlerInterface;
use App\Domain\Message\MessageEnvelope;

final class ScriptedHandler implements MessageHandlerInterface
{
    public int $calls = 0;

    public function __construct(
        private readonly string $messageType,
        private readonly ?\Throwable $exception = null,
        private readonly ?\Closure $onHandle = null,
    ) {
    }

    public function supports(string $messageType): bool
    {
        return $messageType === $this->messageType;
    }

    public function handle(MessageEnvelope $envelope): void
    {
        ++$this->calls;
        if (null !== $this->onHandle) {
            ($this->onHandle)($envelope);
        }
        if (null !== $this->exception) {
            throw $this->exception;
        }
    }
}
