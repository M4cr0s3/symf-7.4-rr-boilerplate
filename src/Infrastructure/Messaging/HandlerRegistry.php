<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Domain\Contract\MessageHandlerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class HandlerRegistry
{
    /** @var list<MessageHandlerInterface> */
    private readonly array $handlers;

    /**
     * @param iterable<MessageHandlerInterface> $handlers
     */
    public function __construct(#[AutowireIterator('app.message_handler')] iterable $handlers)
    {
        $list = [];
        foreach ($handlers as $handler) {
            if (!$handler instanceof MessageHandlerInterface) {
                throw new \InvalidArgumentException('Message handlers must implement MessageHandlerInterface.');
            }
            $list[] = $handler;
        }
        $this->handlers = $list;
    }

    public function find(string $messageType): ?MessageHandlerInterface
    {
        foreach ($this->handlers as $handler) {
            if ($handler->supports($messageType)) {
                return $handler;
            }
        }

        return null;
    }
}
