<?php

declare(strict_types=1);

namespace App\Http\Controller\Docs;

use App\Infrastructure\Config\RuntimeConfig;
use Nelmio\ApiDocBundle\Render\Html\Renderer;
use Nelmio\ApiDocBundle\Render\RenderOpenApi;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class DocsController
{
    public function __construct(private RenderOpenApi $renderer)
    {
    }

    #[Route('/docs', name: 'docs_ui', methods: ['GET'])]
    public function ui(): Response
    {
        $this->ensureEnabled();
        $html = $this->renderer->render(RenderOpenApi::HTML, 'default', [
            'ui_renderer' => Renderer::SWAGGERUI,
        ]);

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    #[Route('/docs/openapi.yaml', name: 'docs_openapi_yaml', methods: ['GET'])]
    public function yaml(): Response
    {
        $this->ensureEnabled();

        return new Response($this->renderer->render(RenderOpenApi::YAML, 'default'), 200, [
            'Content-Type' => 'application/yaml; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    #[Route('/docs/openapi.json', name: 'docs_openapi_json', methods: ['GET'])]
    public function json(): Response
    {
        $this->ensureEnabled();

        return new Response($this->renderer->render(RenderOpenApi::JSON, 'default'), 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function ensureEnabled(): void
    {
        $default = 'prod' === ($_SERVER['APP_ENV'] ?? 'dev') ? 'false' : 'true';
        if ('true' !== strtolower(RuntimeConfig::envString('SWAGGER_UI_ENABLED', $default))) {
            throw new NotFoundHttpException('API documentation is disabled.');
        }
    }
}
