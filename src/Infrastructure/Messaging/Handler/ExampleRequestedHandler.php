<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Handler;

use App\Domain\Contract\MessageHandlerInterface;
use App\Domain\Exception\PermanentException;
use App\Domain\Message\MessageEnvelope;
use App\Infrastructure\Clock\Clock;
use App\Infrastructure\Database\Repository\ExampleRepository;
use App\Infrastructure\Redis\ExampleCache;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ExampleRequestedHandler implements MessageHandlerInterface
{
    public function __construct(
        private ExampleRepository $examples,
        private ExampleCache $cache,
        private Clock $clock,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function supports(string $messageType): bool
    {
        return 'skeleton.example.requested' === $messageType;
    }

    public function handle(MessageEnvelope $envelope): void
    {
        $exampleId = $envelope->payload['example_id'] ?? null;
        if (!\is_string($exampleId) || !MessageEnvelope::isUuid($exampleId)) {
            throw new PermanentException('example_id must be a UUID.');
        }

        $example = $this->examples->find($exampleId);
        if (null === $example) {
            throw new PermanentException('Example referenced by the message does not exist.');
        }
        if ('processed' === $example->getStatus()) {
            return;
        }

        $example->markProcessed($this->clock->now());
        $this->entityManager->flush();
        $this->cache->delete($exampleId);
    }
}
