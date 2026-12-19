<?php

declare(strict_types=1);

namespace App\Http\Controller\Api;

use App\Application\Service\ExampleService;
use App\Http\Exception\ApiProblemException;
use App\Http\Request\CreateExampleRequest;
use App\Http\Request\RequestBodyReader;
use App\Http\Response\ApiResponseFactory;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsController]
final readonly class ExampleController
{
    public function __construct(
        private ExampleService $examples,
        private RequestBodyReader $requestBody,
        private ValidatorInterface $validator,
        private ApiResponseFactory $responses,
    ) {
    }

    #[OA\Post(
        path: '/api/v1/examples',
        tags: ['Examples'],
        operationId: 'createExample',
        summary: 'Create an example and enqueue a background job through the transactional outbox',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                ref: '#/components/schemas/CreateExampleRequest',
                examples: [
                    new OA\Examples(
                        example: 'minimal',
                        summary: 'Minimal valid request',
                        value: ['name' => 'First example'],
                    ),
                    new OA\Examples(
                        example: 'withDescription',
                        summary: 'Request with description',
                        value: [
                            'name' => 'First example',
                            'description' => 'Written and enqueued in one MySQL transaction',
                            'emitEvent' => true,
                        ],
                    ),
                ],
            ),
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Example created. The outbox record is committed atomically with it.',
                headers: [
                    new OA\Header(
                        header: 'Location',
                        description: 'URL of the created example.',
                        schema: new OA\Schema(type: 'string'),
                    ),
                    new OA\Header(header: 'X-Request-ID', ref: '#/components/headers/RequestId'),
                ],
                content: new OA\JsonContent(
                    ref: '#/components/schemas/ExampleResponse',
                    examples: [
                        new OA\Examples(
                            example: 'created',
                            value: [
                                'data' => [
                                    'id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a34',
                                    'name' => 'First example',
                                    'description' => 'Written and enqueued in one MySQL transaction',
                                    'status' => 'pending',
                                    'createdAt' => '2026-12-19T12:00:00+00:00',
                                    'processedAt' => null,
                                ],
                                'meta' => [
                                    'request_id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a35',
                                    'correlation_id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a36',
                                ],
                            ],
                        ),
                    ],
                ),
            ),
            new OA\Response(response: 400, ref: '#/components/responses/BadRequest'),
            new OA\Response(response: 415, ref: '#/components/responses/UnsupportedMediaType'),
            new OA\Response(response: 405, ref: '#/components/responses/MethodNotAllowed'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/InternalError'),
        ],
    )]
    #[Route('/examples', name: 'api_examples_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $input = $this->requestBody->read($request, CreateExampleRequest::class);
        $violations = $this->validator->validate($input);

        if (\count($violations) > 0) {
            $details = [];
            foreach ($violations as $violation) {
                $details[] = [
                    'field' => $violation->getPropertyPath(),
                    'message' => $violation->getMessage(),
                    'code' => (string) $violation->getCode(),
                ];
            }
            throw new ApiProblemException(422, 'VALIDATION_ERROR', 'Validation failed', $details);
        }

        $view = $this->examples->create(
            name: (string) $input->name,
            description: \is_string($input->description) ? $input->description : null,
            emitEvent: (bool) $input->emitEvent,
        );

        return $this->responses->success($view, 201, [
            'Location' => '/api/v1/examples/'.$view->id,
            'Cache-Control' => 'no-store',
        ]);
    }

    #[OA\Get(
        path: '/api/v1/examples/{id}',
        tags: ['Examples'],
        operationId: 'getExample',
        summary: 'Get an example by its UUID',
        parameters: [
            new OA\PathParameter(
                name: 'id',
                description: 'Example identifier.',
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Current state of the example. The cache is optional; MySQL is the source of truth.',
                headers: [
                    new OA\Header(header: 'X-Request-ID', ref: '#/components/headers/RequestId'),
                ],
                content: new OA\JsonContent(
                    ref: '#/components/schemas/ExampleResponse',
                    examples: [
                        new OA\Examples(
                            example: 'processed',
                            value: [
                                'data' => [
                                    'id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a34',
                                    'name' => 'First example',
                                    'description' => 'Written and enqueued in one MySQL transaction',
                                    'status' => 'processed',
                                    'createdAt' => '2026-12-19T12:00:00+00:00',
                                    'processedAt' => '2026-12-19T12:00:02+00:00',
                                ],
                                'meta' => [
                                    'request_id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a37',
                                    'correlation_id' => '019bbda7-0bc8-7c4d-a0e1-d2e6e51c2a36',
                                ],
                            ],
                        ),
                    ],
                ),
            ),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 405, ref: '#/components/responses/MethodNotAllowed'),
            new OA\Response(response: 500, ref: '#/components/responses/InternalError'),
        ],
    )]
    #[Route('/examples/{id}', name: 'api_examples_get', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return $this->responses->success($this->examples->get($id), 200, ['Cache-Control' => 'no-store']);
    }
}
