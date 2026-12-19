<?php

declare(strict_types=1);

use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\SentryReporter;
use App\Infrastructure\Runtime\OperationRuntime;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as Psr7Response;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;

require dirname(__DIR__).'/config/bootstrap.php';

$kernel = app_boot_kernel('http');
$container = $kernel->getContainer();
$runtime = $container->get(OperationRuntime::class);
$loggers = $container->get(ChannelLoggerFactory::class);
$sentry = $container->get(SentryReporter::class);
\assert($runtime instanceof OperationRuntime);
\assert($loggers instanceof ChannelLoggerFactory);
\assert($sentry instanceof SentryReporter);

$factory = new Psr17Factory();
$worker = Worker::create();
$psr7 = new PSR7Worker($worker, $factory, $factory, $factory);
$foundationFactory = new HttpFoundationFactory();
$httpMessageFactory = new PsrHttpFactory($factory, $factory, $factory, $factory);

while (true) {
    try {
        $psrRequest = $psr7->waitRequest();
    } catch (Throwable $exception) {
        $loggers->get('http')->warning('http.malformed_request', ['exception' => $exception]);
        $psr7->respond(new Psr7Response(400, ['Content-Type' => 'application/json'], '{"error":{"code":"BAD_REQUEST","message":"Malformed HTTP request.","details":[]}}'));
        continue;
    }

    if (null === $psrRequest) {
        break;
    }

    $operation = null;
    $failure = null;

    try {
        $headers = [];
        foreach ($psrRequest->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = implode(', ', $values);
        }
        $method = $psrRequest->getMethod();
        $operation = $runtime->begin(
            kind: 'http',
            spanName: 'HTTP '.$method,
            headers: $headers,
            attributes: [
                'http.request.method' => $method,
                'url.path' => $psrRequest->getUri()->getPath(),
            ],
        );

        $request = $foundationFactory->createRequest($psrRequest);
        $response = $kernel->handle($request);
        $psrResponse = $httpMessageFactory->createResponse($response);
        $kernel->terminate($request, $response);
        $psr7->respond($psrResponse);
    } catch (Throwable $exception) {
        $failure = $exception;
        $requestId = $operation?->context->requestId;
        $correlationId = $operation?->context->correlationId;
        try {
            $sentry->report($exception, ['error_code' => 'INTERNAL_ERROR', 'http_method' => $method ?? 'unknown']);
            $loggers->get('http')->error('http.unhandled_exception', ['exception' => $exception]);
        } catch (Throwable) {
        }

        $body = json_encode([
            'error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Internal server error.', 'details' => []],
            'meta' => ['request_id' => $requestId, 'correlation_id' => $correlationId],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'];
        if (null !== $requestId) {
            $headers['X-Request-ID'] = $requestId;
        }
        if (null !== $correlationId) {
            $headers['X-Correlation-ID'] = $correlationId;
        }
        try {
            $psr7->respond(new Psr7Response(500, $headers, false === $body ? null : $body));
        } catch (Throwable $transportFailure) {
            $loggers->get('http')->error('http.response_transport_failed', ['exception' => $transportFailure]);
            break;
        }
    } finally {
        if (null !== $operation) {
            $runtime->finish($operation, $failure);
        }
    }
}
