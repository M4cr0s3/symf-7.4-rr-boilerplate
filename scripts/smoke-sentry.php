<?php

declare(strict_types=1);

use App\Infrastructure\Observability\SentryReporter;
use App\Infrastructure\Runtime\OperationRuntime;

require dirname(__DIR__).'/config/bootstrap.php';

$kernel = app_boot_kernel('cli');
$container = $kernel->getContainer();
$runtime = $container->get(OperationRuntime::class);
$sentry = $container->get(SentryReporter::class);
\assert($runtime instanceof OperationRuntime);
\assert($sentry instanceof SentryReporter);

$operation = $runtime->begin('cli', 'sentry-smoke');
try {
    $sentry->report(new RuntimeException('api-skeleton local Sentry smoke'));
    echo "Sentry smoke event queued.\n";
} finally {
    $runtime->finish($operation);
}

