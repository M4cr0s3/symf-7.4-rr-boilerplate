<?php

declare(strict_types=1);

namespace App\Application\DTO;

use App\Infrastructure\Database\Entity\Example;

final readonly class ExampleView
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $description,
        public string $status,
        public string $createdAt,
        public ?string $processedAt,
    ) {
    }

    public static function fromEntity(Example $example): self
    {
        return new self(
            id: $example->getId(),
            name: $example->getName(),
            description: $example->getDescription(),
            status: $example->getStatus(),
            createdAt: $example->getCreatedAt()->format(\DateTimeInterface::ATOM),
            processedAt: $example->getProcessedAt()?->format(\DateTimeInterface::ATOM),
        );
    }

    /**
     * @return array{id: string, name: string, description: string|null, status: string, createdAt: string, processedAt: string|null}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status,
            'createdAt' => $this->createdAt,
            'processedAt' => $this->processedAt,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        foreach (['id', 'name', 'status', 'createdAt'] as $key) {
            if (!isset($data[$key]) || !\is_string($data[$key])) {
                return null;
            }
        }

        return new self(
            id: $data['id'],
            name: $data['name'],
            description: \is_string($data['description'] ?? null) ? $data['description'] : null,
            status: $data['status'],
            createdAt: $data['createdAt'],
            processedAt: \is_string($data['processedAt'] ?? null) ? $data['processedAt'] : null,
        );
    }
}
