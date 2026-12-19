<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Tests\Functional\FunctionalTestCase;
use Opis\JsonSchema\Validator;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Yaml\Yaml;

final class OpenApiContractTest extends FunctionalTestCase
{
    /** @var array<string, mixed> */
    private array $spec;

    private Validator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spec = Yaml::parseFile(dirname(__DIR__, 2).'/openapi/openapi.yaml');
        self::assertIsArray($this->spec);
        self::assertSame('3.1.0', $this->spec['openapi']);
        $this->validator = new Validator();
    }

    public function testEveryApiRouteIsDocumentedAndEveryDocumentedOperationExists(): void
    {
        $router = static::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        $actual = [];
        foreach ($router->getRouteCollection() as $route) {
            if (str_starts_with((string) $route->getPath(), '/api/')) {
                foreach ($route->getMethods() ?: ['GET'] as $method) {
                    $actual[strtolower($method).' '.$route->getPath()] = true;
                }
            }
        }
        $documented = [];
        foreach ($this->spec['paths'] as $path => $pathItem) {
            foreach (array_keys($pathItem) as $method) {
                if (\in_array($method, ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'], true)) {
                    $documented[$method.' '.$path] = true;
                }
            }
        }
        ksort($actual);
        ksort($documented);
        self::assertSame(array_keys($documented), array_keys($actual));
    }

    public function testRealHttpResponsesConformToOpenApiSchemas(): void
    {
        $created = $this->jsonRequest('POST', '/api/v1/examples', ['name' => 'Contract example', 'emitEvent' => false]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $this->assertResponseMatches($created->getContent(), '/api/v1/examples', 'post', '201');

        $id = (string) $this->decode($created)['data']['id'];
        $get = $this->request('GET', '/api/v1/examples/'.$id);
        self::assertSame(200, $get->getStatusCode());
        $this->assertResponseMatches($get->getContent(), '/api/v1/examples/{id}', 'get', '200');

        $invalidJson = $this->request('POST', '/api/v1/examples', '{nope', ['Content-Type' => 'application/json']);
        self::assertSame(400, $invalidJson->getStatusCode());
        $this->assertResponseMatches($invalidJson->getContent(), '/api/v1/examples', 'post', '400');

        $validation = $this->jsonRequest('POST', '/api/v1/examples', ['name' => '']);
        self::assertSame(422, $validation->getStatusCode());
        $this->assertResponseMatches($validation->getContent(), '/api/v1/examples', 'post', '422');

        $unsupported = $this->request('POST', '/api/v1/examples', 'x', ['Content-Type' => 'text/plain']);
        self::assertSame(415, $unsupported->getStatusCode());
        $this->assertResponseMatches($unsupported->getContent(), '/api/v1/examples', 'post', '415');

        $missing = $this->request('GET', '/api/v1/examples/'.Uuid::v7()->toRfc4122());
        self::assertSame(404, $missing->getStatusCode());
        $this->assertResponseMatches($missing->getContent(), '/api/v1/examples/{id}', 'get', '404');

        $method = $this->request('DELETE', '/api/v1/examples/'.Uuid::v7()->toRfc4122());
        self::assertSame(405, $method->getStatusCode());
        $this->assertResponseMatches($method->getContent(), '/api/v1/examples/{id}', 'get', '405');
    }

    public function testSpecificationExamplesConformToTheirOwnSchemas(): void
    {
        $responses = [['/api/v1/examples', 'post', '201'], ['/api/v1/examples/{id}', 'get', '200']];
        foreach ($responses as [$path, $method, $status]) {
            $media = $this->spec['paths'][$path][$method]['responses'][$status]['content']['application/json'];
            $schema = $this->resolve($media['schema'], []);
            foreach ($media['examples'] as $name => $example) {
                $result = $this->validator->validate($this->toObject($example['value']), $this->toObject($schema));
                self::assertTrue($result->isValid(), \sprintf('Spec example %s %s %s %s is invalid: %s', $path, $method, $status, $name, json_encode($result->error())));
            }
        }
    }

    private function assertResponseMatches(string|false $content, string $path, string $method, string $status): void
    {
        self::assertIsString($content);
        $response = $this->resolve($this->spec['paths'][$path][$method]['responses'][$status], []);
        $schema = $response['content']['application/json']['schema'];
        $result = $this->validator->validate(
            json_decode($content, false, 512, JSON_THROW_ON_ERROR),
            $this->toObject($this->resolve($schema, [])),
        );
        self::assertTrue($result->isValid(), \sprintf(
            'Response %s %s %s violates OpenAPI schema: %s',
            $method,
            $path,
            $status,
            json_encode($result->error(), JSON_UNESCAPED_SLASHES),
        ));
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, bool>  $seen
     *
     * @return array<string, mixed>
     */
    private function resolve(array $node, array $seen): array
    {
        if (isset($node['$ref']) && \is_string($node['$ref'])) {
            $ref = $node['$ref'];
            if (isset($seen[$ref])) {
                throw new \RuntimeException('Recursive schema references are not supported by this test resolver.');
            }
            if (!str_starts_with($ref, '#/')) {
                throw new \RuntimeException('Only local OpenAPI references are allowed.');
            }
            $target = $this->spec;
            foreach (explode('/', substr($ref, 2)) as $segment) {
                $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
                if (!\is_array($target) || !array_key_exists($segment, $target)) {
                    throw new \RuntimeException('Unresolved OpenAPI reference: '.$ref);
                }
                $target = $target[$segment];
            }
            if (!\is_array($target)) {
                throw new \RuntimeException('Reference does not point to a schema object: '.$ref);
            }
            $seen[$ref] = true;

            return $this->resolve($target, $seen);
        }

        $resolved = [];
        foreach ($node as $key => $value) {
            if (\is_array($value)) {
                if (array_is_list($value)) {
                    $resolved[$key] = array_map(
                        fn (mixed $item): mixed => \is_array($item) ? $this->resolve($item, $seen) : $item,
                        $value,
                    );
                } else {
                    $resolved[$key] = $this->resolve($value, $seen);
                }
            } else {
                $resolved[$key] = $value;
            }
        }

        return $resolved;
    }

    private function toObject(mixed $value): object
    {
        $object = json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($object);

        return $object;
    }
}
