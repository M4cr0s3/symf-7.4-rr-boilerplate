<?php

declare(strict_types=1);

namespace App\Domain\Message;

use App\Domain\Exception\InvalidMessageException;

final readonly class MessageEnvelope
{
    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $messageId,
        public string $messageType,
        public int $schemaVersion,
        public string $correlationId,
        public string $createdAt,
        public array $payload,
        public array $headers = [],
    ) {
    }

    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidMessageException('Message body is not valid JSON.', 0, $exception);
        }
        if (!\is_array($data)) {
            throw new InvalidMessageException('Message envelope must be a JSON object.');
        }

        $messageId = $data['message_id'] ?? null;
        $messageType = $data['message_type'] ?? null;
        $schemaVersion = $data['schema_version'] ?? null;
        $correlationId = $data['correlation_id'] ?? null;
        $createdAt = $data['created_at'] ?? null;
        $payload = $data['payload'] ?? null;
        $headers = $data['headers'] ?? [];

        if (!\is_string($messageId) || !self::isUuid($messageId)) {
            throw new InvalidMessageException('message_id must be a UUID.');
        }
        if (!\is_string($messageType) || '' === $messageType || \strlen($messageType) > 191) {
            throw new InvalidMessageException('message_type must be a non-empty string of at most 191 characters.');
        }
        if (!\is_int($schemaVersion)) {
            throw new InvalidMessageException('schema_version must be an integer.');
        }
        if (1 !== $schemaVersion) {
            throw new InvalidMessageException(\sprintf('Unsupported message schema_version %d.', $schemaVersion));
        }
        if (!\is_string($correlationId) || !self::isUuid($correlationId)) {
            throw new InvalidMessageException('correlation_id must be a UUID.');
        }
        if (!\is_string($createdAt) || '' === $createdAt) {
            throw new InvalidMessageException('created_at must be an ISO-8601 timestamp.');
        }
        try {
            new \DateTimeImmutable($createdAt);
        } catch (\Exception) {
            throw new InvalidMessageException('created_at must be an ISO-8601 timestamp.');
        }
        if (!\is_array($payload)) {
            throw new InvalidMessageException('payload must be a JSON object or array.');
        }
        if (!\is_array($headers)) {
            throw new InvalidMessageException('headers must be a JSON object.');
        }
        $normalizedHeaders = [];
        foreach ($headers as $key => $value) {
            if (!\is_string($key) || !\is_string($value)) {
                throw new InvalidMessageException('Message headers must be string-to-string pairs.');
            }
            $normalizedHeaders[$key] = $value;
        }

        return new self(
            messageId: $messageId,
            messageType: $messageType,
            schemaVersion: $schemaVersion,
            correlationId: $correlationId,
            createdAt: $createdAt,
            payload: $payload,
            headers: $normalizedHeaders,
        );
    }

    public function toJson(): string
    {
        return json_encode([
            'message_id' => $this->messageId,
            'message_type' => $this->messageType,
            'schema_version' => $this->schemaVersion,
            'correlation_id' => $this->correlationId,
            'created_at' => $this->createdAt,
            'payload' => $this->payload,
            'headers' => [] === $this->headers ? new \stdClass() : $this->headers,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, string> $changes
     */
    public function withHeaders(array $changes): self
    {
        $headers = $this->headers;
        foreach ($changes as $key => $value) {
            $headers[$key] = $value;
        }

        return new self(
            $this->messageId,
            $this->messageType,
            $this->schemaVersion,
            $this->correlationId,
            $this->createdAt,
            $this->payload,
            $headers,
        );
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[$name] ?? $default;
    }

    public function attempt(): int
    {
        $attempt = $this->headers['attempt'] ?? '1';

        return ctype_digit($attempt) && (int) $attempt > 0 ? (int) $attempt : 1;
    }

    public static function isUuid(string $value): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value);
    }
}
