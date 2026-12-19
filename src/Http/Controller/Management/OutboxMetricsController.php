<?php

declare(strict_types=1);

namespace App\Http\Controller\Management;

use App\Infrastructure\Database\OutboxMetrics;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class OutboxMetricsController
{
    public function __construct(private OutboxMetrics $metrics)
    {
    }

    #[Route('/metrics', name: 'internal_outbox_metrics', methods: ['GET'])]
    public function metrics(): Response
    {
        return new Response($this->metrics->render(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
