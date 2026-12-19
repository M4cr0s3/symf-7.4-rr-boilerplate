<?php

declare(strict_types=1);

namespace App\Infrastructure\Redis;

use App\Infrastructure\Config\RuntimeConfig;
use Predis\Client;
use Predis\ClientInterface;

final class RedisClientFactory
{
    public static function create(RuntimeConfig $config): ClientInterface
    {
        return new Client($config->redisUrl, [
            'timeout' => 1.5,
            'read_write_timeout' => 1.5,
        ]);
    }
}
