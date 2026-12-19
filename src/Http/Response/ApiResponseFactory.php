<?php

declare(strict_types=1);

namespace App\Http\Response;

use App\Infrastructure\Runtime\OperationContextHolder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class ApiResponseFactory
{
    public function __construct(
        private SerializerInterface $serializer,
        private OperationContextHolder $operationContext,
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public function success(mixed $data, int $status = 200, array $headers = []): JsonResponse
    {
        return $this->json([
            'data' => $data,
            'meta' => $this->meta(),
        ], $status, $headers);
    }

    /**
     * @param list<array<string, mixed>> $details
     * @param array<string, string>      $headers
     */
    public function error(string $code, string $message, array $details = [], int $status = 400, array $headers = []): JsonResponse
    {
        return $this->json([
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => $details,
            ],
            'meta' => $this->meta(),
        ], $status, $headers);
    }

    /**
     * @return array{request_id: string|null, correlation_id: string|null}
     */
    private function meta(): array
    {
        $context = $this->operationContext->get();

        return [
            'request_id' => $context?->requestId,
            'correlation_id' => $context?->correlationId,
        ];
    }

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $headers
     */
    private function json(array $payload, int $status, array $headers): JsonResponse
    {
        $context = $this->operationContext->get();
        $trackingHeaders = [];
        if (null !== $context) {
            $trackingHeaders = [
                'X-Request-ID' => $context->requestId,
                'X-Correlation-ID' => $context->correlationId,
            ];
        }

        $json = $this->serializer->serialize($payload, 'json', [
            'json_encode_options' => JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ]);

        return JsonResponse::fromJsonString($json, $status, array_replace($trackingHeaders, $headers));
    }
}
