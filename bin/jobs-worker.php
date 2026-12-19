<?php

declare(strict_types=1);

use App\Infrastructure\Messaging\JobWorker;
use App\Infrastructure\Observability\Tracing;
use Spiral\RoadRunner\Jobs\Consumer;

require dirname(__DIR__).'/config/bootstrap.php';

$kernel = app_boot_kernel('jobs');
$container = $kernel->getContainer();
$worker = $container->get(JobWorker::class);
$tracing = $container->get(Tracing::class);
\assert($worker instanceof JobWorker);
\assert($tracing instanceof Tracing);

$consumer = new Consumer();
while (null !== ($task = $consumer->waitTask())) {
    $worker->process($task);
}

$tracing->forceFlush();
$tracing->shutdown();
