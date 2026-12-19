<?php

declare(strict_types=1);

use App\Infrastructure\Config\RuntimeConfig;
use App\Infrastructure\Messaging\MessagingConfig;
use App\Infrastructure\Messaging\QueueDefinition;
use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__).'/config/bootstrap.php';

$outputPath = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--output=')) {
        $outputPath = substr($argument, strlen('--output='));
    }
}
if (null === $outputPath || '' === $outputPath) {
    fwrite(STDERR, "Usage: php bin/render-jobs-config.php --output=/path/to/rr-jobs.yaml\n");
    exit(64);
}

$root = dirname(__DIR__);
$messaging = new MessagingConfig($root.'/config/messaging.yaml');
$all = $messaging->queues();
$requested = trim(RuntimeConfig::envString('APP_JOBS_QUEUES', ''));
$selected = '' === $requested
    ? array_keys($all)
    : array_map('trim', explode(',', $requested));
$selected = array_values(array_unique(array_filter($selected)));
if ([] === $selected) {
    fwrite(STDERR, "APP_JOBS_QUEUES produced an empty consumer selection.\n");
    exit(64);
}

$defaultWorkers = max(1, RuntimeConfig::envInt('JOBS_WORKERS', 1));
$maxJobs = max(0, RuntimeConfig::envInt('JOBS_MAX_JOBS', 500));
$memory = max(32, RuntimeConfig::envInt('JOBS_MAX_MEMORY_MB', 128));
$dlqWorkers = max(1, RuntimeConfig::envInt('JOBS_DLQ_WORKERS', 1));
$pools = [];
$pipelines = [];
$consume = [];

/**
 * @return array<string, mixed>
 */
function worker_pool(int $workers, int $maxJobs, int $memory, int $execTtl): array
{
    return [
        'num_workers' => $workers,
        'max_jobs' => $maxJobs,
        'allocate_timeout' => '15s',
        'destroy_timeout' => '15s',
        'supervisor' => [
            'watch_tick' => '1s',
            'ttl' => '3600s',
            'idle_ttl' => '3600s',
            'max_worker_memory' => $memory,
            'exec_ttl' => $execTtl.'s',
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function exchange_config(): array
{
    return [
        'name' => MessagingConfig::EXCHANGE,
        'type' => 'direct',
        'durable' => true,
        'auto_delete' => false,
        'declare' => true,
    ];
}

foreach ($selected as $queueName) {
    $queue = $all[$queueName] ?? null;
    if (!$queue instanceof QueueDefinition) {
        fwrite(STDERR, \sprintf("Unknown queue in APP_JOBS_QUEUES: %s\n", $queueName));
        exit(64);
    }

    $safe = strtoupper(preg_replace('/[^a-zA-Z0-9]+/', '_', $queue->name) ?? 'queue');
    $workers = max(1, RuntimeConfig::envInt('JOBS_WORKERS_'.$safe, $defaultWorkers));
    $workPool = $queue->poolName();
    $dlqPool = $queue->dlqPoolName();
    $pools[$workPool] = worker_pool($workers, $maxJobs, $memory, $queue->jobTimeoutSeconds);
    $pools[$dlqPool] = worker_pool($dlqWorkers, $maxJobs, $memory, 30);
    $consume[] = $queue->rrWorkPipelineName();
    $consume[] = $queue->rrDlqPipelineName();

    $pipelines[$queue->rrWorkPipelineName()] = [
        'driver' => 'amqp',
        'pool' => $workPool,
        'config' => [
            'connection' => 'rabbit',
            'prefetch' => $queue->prefetch,
            'redial_timeout' => 60,
            'exchange' => exchange_config(),
            'queue' => [
                'name' => $queue->name,
                'routing_key' => $queue->name,
                'durable' => true,
                'auto_delete' => false,
                'exclusive' => false,
                'delete_on_stop' => false,
                'multiple_ack' => false,
                'requeue_on_fail' => false,
                'headers' => [
                    'x-dead-letter-exchange' => MessagingConfig::EXCHANGE,
                    'x-dead-letter-routing-key' => $queue->dlqName(),
                ],
                'declare' => true,
            ],
        ],
    ];

    $pipelines[$queue->rrDlqPipelineName()] = [
        'driver' => 'amqp',
        'pool' => $dlqPool,
        'config' => [
            'connection' => 'rabbit',
            'prefetch' => $queue->prefetch,
            'redial_timeout' => 60,
            'exchange' => exchange_config(),
            'queue' => [
                'name' => $queue->dlqName(),
                'routing_key' => $queue->dlqName(),
                'durable' => true,
                'auto_delete' => false,
                'exclusive' => false,
                'delete_on_stop' => false,
                'multiple_ack' => false,
                'requeue_on_fail' => false,
                'declare' => true,
            ],
        ],
    ];
}

$amqpUrl = RuntimeConfig::envString('AMQP_URL', '');
if ('' === $amqpUrl) {
    fwrite(STDERR, "AMQP_URL is required to render the jobs configuration.\n");
    exit(78);
}

$config = [
    'version' => '3',
    'logs' => [
        'mode' => 'production',
        'level' => 'info',
        'encoding' => 'json',
        'output' => ['stderr'],
        'err_output' => ['stderr'],
        'channels' => [
            'worker' => [
                'mode' => 'raw',
                'level' => 'info',
                'output' => ['stderr'],
                'err_output' => ['stderr'],
            ],
        ],
    ],
    'endure' => ['grace_period' => '75s'],
    'rpc' => ['listen' => 'tcp://127.0.0.1:6001'],
    'server' => ['command' => 'php /app/bin/jobs-worker.php', 'relay' => 'pipes'],
    'amqp' => ['rabbit' => ['addr' => $amqpUrl]],
    'jobs' => [
        'timeout' => 60,
        'pools' => $pools,
        'consume' => $consume,
        'pipelines' => $pipelines,
    ],
    'metrics' => [
        'address' => '0.0.0.0:9464',
        'labels' => ['service' => 'api-skeleton', 'role' => 'jobs'],
        'collect' => [
            'app_jobs_processed_total' => [
                'type' => 'counter',
                'help' => 'Processed job attempts by outcome.',
                'labels' => ['queue', 'outcome'],
            ],
            'app_jobs_duration_seconds' => [
                'type' => 'histogram',
                'help' => 'Job attempt processing duration in seconds.',
                'labels' => ['queue', 'outcome'],
            ],
            'app_jobs_errors_total' => [
                'type' => 'counter',
                'help' => 'Job errors by bounded failure class.',
                'labels' => ['queue', 'failure_class'],
            ],
            'app_jobs_retries_total' => [
                'type' => 'counter',
                'help' => 'Jobs scheduled for a delayed retry.',
                'labels' => ['queue'],
            ],
            'app_http_requests_total' => [
                'type' => 'counter',
                'help' => 'Total HTTP requests handled by the application.',
                'labels' => ['method', 'route', 'status'],
            ],
            'app_http_request_duration_seconds' => [
                'type' => 'histogram',
                'help' => 'HTTP request duration in seconds.',
                'labels' => ['method', 'route'],
            ],
            'app_http_errors_total' => [
                'type' => 'counter',
                'help' => 'HTTP responses with status 4xx or 5xx.',
                'labels' => ['method', 'route', 'status'],
            ],
        ],
    ],
    'status' => ['address' => '0.0.0.0:9465'],
];

$yaml = Yaml::dump($config, 12, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
if (false === file_put_contents($outputPath, $yaml, LOCK_EX)) {
    fwrite(STDERR, "Could not write RoadRunner jobs config.\n");
    exit(73);
}
@chmod($outputPath, 0o600);
