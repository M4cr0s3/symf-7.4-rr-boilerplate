<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use Nelmio\ApiDocBundle\Render\RenderOpenApi;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class OpenApiDocumentationSyncTest extends KernelTestCase
{
    public function testCommittedSpecificationMatchesNelmioGeneration(): void
    {
        $renderer = static::getContainer()->get(RenderOpenApi::class);
        self::assertInstanceOf(RenderOpenApi::class, $renderer);

        $generated = trim($renderer->render(RenderOpenApi::YAML, 'default'));
        $committed = trim((string) file_get_contents(\dirname(__DIR__, 2).'/openapi/openapi.yaml'));

        self::assertSame(
            $generated,
            $committed,
            'openapi/openapi.yaml is out of date. Regenerate it with: php bin/console nelmio:apidoc:dump --format=yaml > openapi/openapi.yaml',
        );
    }
}
