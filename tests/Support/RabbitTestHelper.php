<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Infrastructure\Messaging\AmqpConnectionFactory;
use App\Infrastructure\Messaging\MessagingConfig;
use App\Infrastructure\Messaging\RabbitTopology;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;

final readonly class RabbitTestHelper
{
    public function __construct(
        private AmqpConnectionFactory $connections,
        private MessagingConfig $config,
    ) {
    }

    public function declareAndPurge(): void
    {
        new RabbitTopology($this->connections, $this->config)->declare();
        $connection = $this->connections->connect(3.0, 'phpunit');
        try {
            $channel = $connection->channel();
            foreach ($this->queueNames() as $queue) {
                $channel->queue_purge($queue);
            }
            $channel->close();
        } finally {
            $connection->close();
        }
    }

    public function count(string $queue): int
    {
        $connection = $this->connections->connect(3.0, 'phpunit');
        try {
            $channel = $connection->channel();
            $result = $channel->queue_declare($queue, true);
            $channel->close();

            return (int) $result[1];
        } finally {
            $connection->close();
        }
    }

    public function getOne(string $queue): ?AMQPMessage
    {
        $connection = $this->connections->connect(3.0, 'phpunit');
        try {
            $channel = $connection->channel();
            /** @var AMQPMessage|null $message */
            $message = $channel->basic_get($queue, true);
            $channel->close();

            return $message;
        } finally {
            $connection->close();
        }
    }

    public function purgeWorkQueue(string $queue): void
    {
        $connection = $this->connections->connect(3.0, 'phpunit');
        try {
            $channel = $connection->channel();
            $definition = $this->config->queue($queue);
            $channel->queue_purge($definition->name);
            $channel->queue_purge($definition->dlqName());
            foreach ($this->config->allRetryTtls($definition) as $ttl) {
                $channel->queue_purge(RabbitTopology::retryQueueName($definition->name, $ttl));
            }
            $channel->close();
        } finally {
            $connection->close();
        }
    }

    public function channel(): AMQPChannel
    {
        return $this->connections->connect(3.0, 'phpunit')->channel();
    }

    /**
     * @return list<string>
     */
    private function queueNames(): array
    {
        $names = [];
        foreach ($this->config->queues() as $definition) {
            $names[] = $definition->name;
            $names[] = $definition->dlqName();
            foreach ($this->config->allRetryTtls($definition) as $ttl) {
                $names[] = RabbitTopology::retryQueueName($definition->name, $ttl);
            }
        }

        return array_values(array_unique($names));
    }
}
