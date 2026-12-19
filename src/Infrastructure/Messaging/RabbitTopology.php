<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use PhpAmqpLib\Wire\AMQPTable;

final readonly class RabbitTopology
{
    public function __construct(
        private AmqpConnectionFactory $connections,
        private MessagingConfig $config,
    ) {
    }

    public function declare(): void
    {
        $connection = $this->connections->connect(5.0);
        try {
            $channel = $connection->channel();
            $channel->exchange_declare(MessagingConfig::EXCHANGE, 'direct', false, true, false);

            foreach ($this->config->queues() as $queue) {
                $workArguments = new AMQPTable([
                    'x-dead-letter-exchange' => MessagingConfig::EXCHANGE,
                    'x-dead-letter-routing-key' => $queue->dlqName(),
                ]);
                $channel->queue_declare($queue->name, false, true, false, false, false, $workArguments);
                $channel->queue_bind($queue->name, MessagingConfig::EXCHANGE, $queue->name);

                $channel->queue_declare($queue->dlqName(), false, true, false, false, false, new AMQPTable());
                $channel->queue_bind($queue->dlqName(), MessagingConfig::EXCHANGE, $queue->dlqName());

                foreach ($this->config->allRetryTtls($queue) as $ttl) {
                    $retryQueue = $this->retryQueueName($queue->name, $ttl);
                    $arguments = new AMQPTable([
                        'x-message-ttl' => $ttl * 1000,
                        'x-dead-letter-exchange' => MessagingConfig::EXCHANGE,
                        'x-dead-letter-routing-key' => $queue->name,
                    ]);
                    $channel->queue_declare($retryQueue, false, true, false, false, false, $arguments);
                    $channel->queue_bind($retryQueue, MessagingConfig::EXCHANGE, $this->retryRoutingKey($queue->name, $ttl));
                }
            }

            $channel->close();
        } finally {
            $connection->close();
        }
    }

    public static function retryQueueName(string $queue, int $ttl): string
    {
        return $queue.'.retry.'.$ttl.'s';
    }

    public static function retryRoutingKey(string $queue, int $ttl): string
    {
        return 'retry.'.$queue.'.'.$ttl;
    }
}
