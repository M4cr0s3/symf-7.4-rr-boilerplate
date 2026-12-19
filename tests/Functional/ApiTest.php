<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Component\Uid\Uuid;

final class ApiTest extends FunctionalTestCase
{
    public function testCreateAndGetReturnTheUnifiedContractAndTrackingHeaders(): void
    {
        $correlationId = Uuid::v7()->toRfc4122();
        $response = $this->jsonRequest('POST', '/api/v1/examples', [
            'name' => 'Functional example',
            'description' => 'created through WebTestCase',
            'emitEvent' => false,
        ], ['X-Correlation-ID' => $correlationId]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $body = $this->decode($response);
        self::assertSame(['data', 'meta'], array_keys($body));
        self::assertSame('pending', $body['data']['status']);
        self::assertSame($correlationId, $body['meta']['correlation_id']);
        self::assertTrue(Uuid::isValid((string) $body['meta']['request_id']));
        self::assertSame($body['meta']['request_id'], $response->headers->get('X-Request-ID'));
        self::assertSame($correlationId, $response->headers->get('X-Correlation-ID'));
        self::assertSame('/api/v1/examples/'.$body['data']['id'], $response->headers->get('Location'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM examples'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM outbox_messages'));

        $id = (string) $body['data']['id'];
        $get = $this->request('GET', '/api/v1/examples/'.$id, null, ['Accept' => 'application/json']);
        self::assertSame(200, $get->getStatusCode());
        $getBody = $this->decode($get);
        self::assertSame($id, $getBody['data']['id']);
        self::assertSame('Functional example', $getBody['data']['name']);
        self::assertNotSame($body['meta']['request_id'], $getBody['meta']['request_id']);
        self::assertSame($getBody['meta']['request_id'], $get->headers->get('X-Request-ID'));
        self::assertTrue(Uuid::isValid((string) $getBody['meta']['correlation_id']));
    }

    public function testCreateWithEventWritesBusinessRowAndOutboxRowAtomically(): void
    {
        $response = $this->jsonRequest('POST', '/api/v1/examples', ['name' => 'Outbox example']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $body = $this->decode($response);

        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM examples'));
        $outbox = $this->db->fetchAssociative('SELECT * FROM outbox_messages');
        self::assertIsArray($outbox);
        self::assertSame('pending', $outbox['status']);
        self::assertSame('app.processing', $outbox['queue_name']);
        self::assertSame('skeleton.example.requested', $outbox['message_type']);
        $payload = json_decode((string) $outbox['payload'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($body['data']['id'], $payload['example_id']);
        $headers = json_decode((string) $outbox['headers'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($outbox['message_id'], $headers['message_id']);
        self::assertSame($body['meta']['correlation_id'], $headers['correlation_id']);
    }

    public function testValidationAndErrorResponsesUseStableCodesAndDoNotLeakInternals(): void
    {
        $invalidJson = $this->request('POST', '/api/v1/examples', '{broken', ['Content-Type' => 'application/json']);
        self::assertSame(400, $invalidJson->getStatusCode());
        $body = $this->decode($invalidJson);
        self::assertSame('INVALID_JSON', $body['error']['code']);
        self::assertSame([], $body['error']['details']);
        self::assertSame($body['meta']['request_id'], $invalidJson->headers->get('X-Request-ID'));

        $validation = $this->jsonRequest('POST', '/api/v1/examples', ['name' => '', 'emitEvent' => 'not-a-bool']);
        self::assertSame(422, $validation->getStatusCode());
        $body = $this->decode($validation);
        self::assertSame('VALIDATION_ERROR', $body['error']['code']);
        self::assertSame('Validation failed', $body['error']['message']);
        $fields = array_column($body['error']['details'], 'field');
        self::assertContains('name', $fields);
        self::assertContains('emitEvent', $fields);

        $unsupported = $this->request('POST', '/api/v1/examples', 'name=x', ['Content-Type' => 'application/x-www-form-urlencoded']);
        self::assertSame(415, $unsupported->getStatusCode());
        self::assertSame('UNSUPPORTED_MEDIA_TYPE', $this->decode($unsupported)['error']['code']);

        $notFound = $this->request('GET', '/api/v1/examples/'.Uuid::v7()->toRfc4122());
        self::assertSame(404, $notFound->getStatusCode());
        self::assertSame('NOT_FOUND', $this->decode($notFound)['error']['code']);
        self::assertStringNotContainsString('Exception', (string) $notFound->getContent());

        $methodNotAllowed = $this->request('DELETE', '/api/v1/examples/'.Uuid::v7()->toRfc4122());
        self::assertSame(405, $methodNotAllowed->getStatusCode());
        self::assertSame('METHOD_NOT_ALLOWED', $this->decode($methodNotAllowed)['error']['code']);
    }

    public function testCorsIsConfigurationDrivenAndInternalRoutesAreBlockedOnHttpScope(): void
    {
        $preflight = $this->request('OPTIONS', '/api/v1/examples', null, [
            'Origin' => 'http://localhost:3000',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type',
        ]);
        self::assertSame(204, $preflight->getStatusCode());
        self::assertSame('http://localhost:3000', $preflight->headers->get('Access-Control-Allow-Origin'));
        self::assertStringContainsString('POST', (string) $preflight->headers->get('Access-Control-Allow-Methods'));

        $denied = $this->request('OPTIONS', '/api/v1/examples', null, [
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'POST',
        ]);
        self::assertSame(403, $denied->getStatusCode());
        self::assertSame('CORS_FORBIDDEN', $this->decode($denied)['error']['code']);

        $get = $this->jsonRequest('POST', '/api/v1/examples', ['name' => 'Origin test', 'emitEvent' => false], ['Origin' => 'http://localhost:3000']);
        self::assertSame(201, $get->getStatusCode());
        self::assertSame('http://localhost:3000', $get->headers->get('Access-Control-Allow-Origin'));

        $internal = $this->request('GET', '/internal/health/live');
        self::assertSame(404, $internal->getStatusCode(), 'The public HTTP scope must not expose internal routes.');
        self::assertSame('NOT_FOUND', $this->decode($internal)['error']['code']);
    }

    public function testDocumentationIsAvailableInNonProductionAndConvertsYamlToJson(): void
    {
        $ui = $this->request('GET', '/docs');
        self::assertSame(200, $ui->getStatusCode());
        $html = (string) $ui->getContent();
        self::assertStringContainsString('SwaggerUIBundle', $html);
        self::assertStringNotContainsString('unpkg.com', $html);
        self::assertStringNotContainsString('cdn.jsdelivr.net', $html);
        self::assertDoesNotMatchRegularExpression(
            '/<(?:script|link)\b[^>]*(?:src|href)=["\']https?:/i',
            $html,
            'The documentation page must not load scripts or stylesheets from a third-party CDN.',
        );
        self::assertStringContainsString('<style>', $html, 'Swagger UI CSS must be served from the local bundle.');

        $json = $this->request('GET', '/docs/openapi.json');
        self::assertSame(200, $json->getStatusCode());
        $document = $this->decode($json);
        self::assertSame('3.1.0', $document['openapi']);
        self::assertArrayHasKey('/api/v1/examples', $document['paths']);
    }
}
