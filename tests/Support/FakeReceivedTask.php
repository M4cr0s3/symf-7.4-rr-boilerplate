<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Domain\Message\MessageEnvelope;
use Spiral\RoadRunner\Jobs\Queue\Driver;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;

/**
 * Test double for the RoadRunner task. ACK/NACK/requeue are PHP magic methods
 * on the real implementation rather than interface methods, so a small fake
 * is clearer than a PHPUnit mock.
 */
final class FakeReceivedTask implements ReceivedTaskInterface
{
    public int $ackCount = 0;

    public int $nackCount = 0;

    public int $requeueCount = 0;

    public ?string $nackRedelivery = null;

    private bool $completed = false;

    private bool $successful = false;

    private bool $failed = false;

    /**
     * @param array<string, array<int, string>> $headers
     * @param callable(): void|null             $onAck
     */
    public function __construct(
        private readonly string $messageId,
        private readonly string $name,
        private readonly string $payload,
        private readonly string $pipeline,
        private readonly string $queue,
        private array $headers,
        private readonly ?\Closure $onAck = null,
    ) {
    }

    public static function fromEnvelope(MessageEnvelope $envelope, string $queue = 'app.processing', ?callable $onAck = null): self
    {
        $headers = [];
        foreach ($envelope->headers as $name => $value) {
            $headers[$name] = [$value];
        }

        return new self(
            $envelope->messageId,
            $envelope->messageType,
            $envelope->toJson(),
            $queue,
            $queue,
            $headers,
            null === $onAck ? null : \Closure::fromCallable($onAck),
        );
    }

    public function getId(): string
    {
        return $this->messageId;
    }

    public function getPipeline(): string
    {
        return $this->pipeline;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function getQueue(): string
    {
        return $this->queue;
    }

    public function getDriver(): Driver
    {
        return Driver::AMQP;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[$name]) || isset($this->headers[strtolower($name)]);
    }

    public function getHeader(string $name): array
    {
        return $this->headers[$name] ?? $this->headers[strtolower($name)] ?? [];
    }

    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    public function withHeader(string $name, string|iterable $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = \is_string($value) ? [$value] : array_values($value);

        return $clone;
    }

    public function withAddedHeader(string $name, string|iterable $value): self
    {
        $clone = clone $this;
        $values = \is_string($value) ? [$value] : array_values($value);
        $clone->headers[$name] = array_merge($clone->getHeader($name), $values);

        return $clone;
    }

    public function withoutHeader(string $name): self
    {
        $clone = clone $this;
        unset($clone->headers[$name], $clone->headers[strtolower($name)]);

        return $clone;
    }

    public function withDelay(int $seconds): self
    {
        return clone $this;
    }

    public function ack(): void
    {
        ++$this->ackCount;
        $this->completed = true;
        $this->successful = true;
        if (null !== $this->onAck) {
            ($this->onAck)();
        }
    }

    public function nack(string|\Stringable|\Throwable $message, bool $redelivery = false): void
    {
        ++$this->nackCount;
        $this->nackRedelivery = $redelivery ? 'true' : 'false';
        $this->completed = true;
        $this->failed = true;
    }

    public function requeue(string|\Stringable|\Throwable $message): void
    {
        ++$this->requeueCount;
        $this->completed = true;
    }

    public function complete(): void
    {
        $this->ack();
    }

    public function fail(string|\Stringable|\Throwable $error, bool $requeue = false): void
    {
        $this->nack($error, $requeue);
    }

    public function isCompleted(): bool
    {
        return $this->completed;
    }

    public function isSuccessful(): bool
    {
        return $this->successful;
    }

    public function isFails(): bool
    {
        return $this->failed;
    }
}
