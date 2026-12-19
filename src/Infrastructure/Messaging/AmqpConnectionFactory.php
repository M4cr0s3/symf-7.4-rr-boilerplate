<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Infrastructure\Config\RuntimeConfig;
use PhpAmqpLib\Connection\AMQPStreamConnection;

final readonly class AmqpConnectionFactory
{
    public function __construct(private RuntimeConfig $config)
    {
    }

    public function connect(float $timeout = 3.0, string $connectionName = 'api-skeleton'): AMQPStreamConnection
    {
        $url = $this->config->amqpUrl;
        $parts = parse_url($url);
        if (!\is_array($parts)) {
            throw new \InvalidArgumentException('AMQP_URL is not a valid URL.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!\in_array($scheme, ['amqp', 'amqps'], true)) {
            throw new \InvalidArgumentException('AMQP_URL must use amqp:// or amqps://.');
        }
        $host = (string) ($parts['host'] ?? 'localhost');
        $port = (int) ($parts['port'] ?? ('amqps' === $scheme ? 5671 : 5672));
        $user = rawurldecode((string) ($parts['user'] ?? 'guest'));
        $password = rawurldecode((string) ($parts['pass'] ?? 'guest'));
        $encodedPath = (string) ($parts['path'] ?? '/');
        // Decode after removing the leading separator: /%2f denotes the default vhost "/".
        $vhost = '' === $encodedPath || '/' === $encodedPath ? '/' : rawurldecode(ltrim($encodedPath, '/'));
        $context = null;
        if ('amqps' === $scheme) {
            $context = stream_context_create([
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
        }

        return new AMQPStreamConnection(
            $host,
            $port,
            $user,
            $password,
            $vhost,
            false,
            'AMQPLAIN',
            null,
            'en_US',
            $timeout,
            $timeout,
            $context,
            false,
            0,
            // Bound channel RPCs (channel.open, confirm.select, close) by the
            // same budget as the connection instead of php-amqplib's default
            // "wait forever" channel timeout.
            $timeout,
        );
    }
}
