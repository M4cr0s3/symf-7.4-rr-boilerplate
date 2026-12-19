<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

final class QueryInstrumentedDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly QueryObserver $observer)
    {
        parent::__construct($driver);
    }

    public function connect(#[\SensitiveParameter] array $params): Connection
    {
        return new QueryInstrumentedConnection(parent::connect($params), $this->observer);
    }
}
