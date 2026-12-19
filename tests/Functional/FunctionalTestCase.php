<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Infrastructure\Runtime\OperationRuntime;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

abstract class FunctionalTestCase extends WebTestCase
{
    protected KernelBrowser $client;

    protected Connection $db;

    protected string $previousRole = 'cli';

    protected function setUp(): void
    {
        parent::setUp();
        if ('1' !== getenv('TEST_INTEGRATION')) {
            self::markTestSkipped('Set TEST_INTEGRATION=1 and use the isolated test Compose stack.');
        }

        $this->previousRole = (string) ($_SERVER['APP_ROLE'] ?? 'cli');
        $_SERVER['APP_ROLE'] = $_ENV['APP_ROLE'] = 'http';
        $this->client = static::createClient();
        $this->client->disableReboot();
        $services = static::getContainer();
        $this->db = $services->get(Connection::class);

        foreach (['dead_letter_messages', 'operator_audit_log', 'processed_messages', 'outbox_messages', 'examples'] as $table) {
            $this->db->executeStatement('DELETE FROM '.$table);
        }
        foreach (['app.examples.cache', 'app.alerts.cache'] as $poolId) {
            $pool = $services->get($poolId);
            if ($pool instanceof CacheItemPoolInterface) {
                $pool->clear();
            }
        }
    }

    protected function tearDown(): void
    {
        $_SERVER['APP_ROLE'] = $_ENV['APP_ROLE'] = $this->previousRole;
        parent::tearDown();
    }

    /**
     * Runs one HTTP request inside the same operation boundary used by the RoadRunner
     * worker. The same kernel and container are intentionally reused between calls.
     *
     * @param array<string, string>     $headers
     * @param array<string, string|int> $server
     */
    protected function request(string $method, string $uri, ?string $content = null, array $headers = [], array $server = []): Response
    {
        $flatHeaders = [];
        foreach ($headers as $name => $value) {
            $lower = strtolower($name);
            $flatHeaders[$lower] = $value;
            if ('content-type' === $lower) {
                $server['CONTENT_TYPE'] = $value;
            } elseif ('accept' === $lower) {
                $server['HTTP_ACCEPT'] = $value;
            } else {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
            }
        }

        $runtime = static::getContainer()->get(OperationRuntime::class);
        self::assertInstanceOf(OperationRuntime::class, $runtime);
        $operation = $runtime->begin('http', 'phpunit HTTP '.$method, $flatHeaders);

        try {
            $this->client->request($method, $uri, [], [], $server, $content);
            $response = $this->client->getResponse();
        } finally {
            $runtime->finish($operation);
        }

        return $response;
    }

    /**
     * @param array<string, mixed>  $json
     * @param array<string, string> $headers
     */
    protected function jsonRequest(string $method, string $uri, array $json, array $headers = []): Response
    {
        return $this->request($method, $uri, json_encode($json, JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json'] + $headers);
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
