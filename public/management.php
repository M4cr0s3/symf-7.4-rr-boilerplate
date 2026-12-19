<?php

declare(strict_types=1);

use App\Infrastructure\Runtime\OperationRuntime;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as Psr7Response;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;

require dirname(__DIR__).'/config/bootstrap.php';

// The management listener shares the container with the main process. Never send
// health-check traffic into that process's RoadRunner application metrics.
$_SERVER['METRICS_ENABLED'] = 'false';
$_ENV['METRICS_ENABLED'] = 'false';

$kernel = app_boot_kernel('management');
$container = $kernel->getContainer();
$runtime = $container->get(OperationRuntime::class);
\assert($runtime instanceof OperationRuntime);

$factory = new Psr17Factory();
$psr7 = new PSR7Worker(Worker::create(), $factory, $factory, $factory);
$foundationFactory = new HttpFoundationFactory();
$httpMessageFactory = new PsrHttpFactory($factory, $factory, $factory, $factory);

while (null !== ($psrRequest = $psr7->waitRequest())) {
    $headers = [];
    foreach ($psrRequest->getHeaders() as $name => $values) {
        $headers[strtolower($name)] = implode(', ', $values);
    }
    $method = $psrRequest->getMethod();

    try {
        $operation = $runtime->begin(
            kind: 'management',
            spanName: 'HTTP '.$method,
            headers: $headers,
            attributes: ['http.request.method' => $method, 'url.path' => $psrRequest->getUri()->getPath()],
        );
        try {
            $request = $foundationFactory->createRequest($psrRequest);
            $response = $kernel->handle($request);
            $psrResponse = $httpMessageFactory->createResponse($response);
            $kernel->terminate($request, $response);
            $psr7->respond($psrResponse);
        } finally {
            $runtime->finish($operation);
        }
    } catch (Throwable) {
        // Management responses are intentionally terse and never disclose internal errors.
        $psr7->respond(new Psr7Response(500, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], '{"status":"unavailable"}'));
    }
}
