<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class QueryInstrumentedConnection extends AbstractConnectionMiddleware
{
    public function __construct(Connection $connection, private readonly QueryObserver $observer)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new QueryInstrumentedStatement(parent::prepare($sql), $this->observer, $sql);
    }

    public function query(string $sql): Result
    {
        return $this->observer->observe($sql, fn (): Result => parent::query($sql));
    }

    public function exec(string $sql): int|string
    {
        return $this->observer->observe($sql, fn (): int|string => parent::exec($sql));
    }
}
