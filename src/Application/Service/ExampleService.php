<?php

declare(strict_types=1);

namespace App\Application\Service;

use App\Application\DTO\ExampleView;
use App\Domain\Exception\NotFoundException;
use App\Infrastructure\Clock\Clock;
use App\Infrastructure\Database\Entity\Example;
use App\Infrastructure\Database\Repository\ExampleRepository;
use App\Infrastructure\Messaging\OutboxWriter;
use App\Infrastructure\Redis\ExampleCache;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class ExampleService
{
    public function __construct(
        private Connection $connection,
        private ExampleRepository $examples,
        private OutboxWriter $outbox,
        private ExampleCache $cache,
        private Clock $clock,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function create(string $name, ?string $description, bool $emitEvent): ExampleView
    {
        $id = Uuid::v7()->toRfc4122();
        $now = $this->clock->now();

        $this->connection->transactional(function (Connection $connection) use ($id, $name, $description, $now, $emitEvent): void {
            $example = new Example($id, $name, $description, $now);
            $this->entityManager->persist($example);
            $this->entityManager->flush();

            if ($emitEvent) {
                // The outbox insert uses the same DBAL connection and transaction
                // as the ORM flush above: both changes commit together.
                $this->outbox->enqueue(
                    'app.processing',
                    'skeleton.example.requested',
                    ['example_id' => $id],
                );
            }
        });

        $view = new ExampleView($id, $name, $description, 'pending', $now->format(\DateTimeInterface::ATOM), null);
        $this->cache->put($view);

        return $view;
    }

    public function get(string $id): ExampleView
    {
        $cached = $this->cache->get($id);
        if (null !== $cached) {
            return $cached;
        }

        $example = $this->examples->find($id);
        if (null === $example) {
            throw new NotFoundException('Example not found.');
        }

        $view = ExampleView::fromEntity($example);
        $this->cache->put($view);

        return $view;
    }
}
