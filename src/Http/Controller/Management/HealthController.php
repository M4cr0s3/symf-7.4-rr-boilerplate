<?php

declare(strict_types=1);

namespace App\Http\Controller\Management;

use App\Infrastructure\Health\HealthService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class HealthController
{
    public function __construct(private HealthService $health)
    {
    }

    #[Route('/internal/health/live', name: 'internal_health_live', methods: ['GET'])]
    public function live(): JsonResponse
    {
        return $this->respond($this->health->liveness());
    }

    #[Route('/internal/health/ready', name: 'internal_health_ready', methods: ['GET'])]
    public function ready(): JsonResponse
    {
        return $this->respond($this->health->readiness());
    }

    #[Route('/internal/health/dependencies', name: 'internal_health_dependencies', methods: ['GET'])]
    public function dependencies(): JsonResponse
    {
        $report = $this->health->dependencies();

        return new JsonResponse($report, 'ok' === $report['status'] ? 200 : 503, ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array{status: string, checks: list<array<string, mixed>>} $report
     */
    private function respond(array $report): JsonResponse
    {
        return new JsonResponse($report, 'ok' === $report['status'] ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
