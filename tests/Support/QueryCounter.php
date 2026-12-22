<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * Compte les requêtes SQL envoyées à PostgreSQL, pour prouver qu'une page n'en envoie pas une par ligne (N+1).
 * Un tour de « prepare », « query » ou « exec » compte pour une requête ; BEGIN, COMMIT et SAVEPOINT passent par
 * d'autres méthodes et ne comptent pas.
 */
final class QueryCounter implements Middleware
{
    public static int $count = 0;

    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        ++QueryCounter::$count;

                        return parent::prepare($sql);
                    }

                    public function query(string $sql): Result
                    {
                        ++QueryCounter::$count;

                        return parent::query($sql);
                    }

                    public function exec(string $sql): int|string
                    {
                        ++QueryCounter::$count;

                        return parent::exec($sql);
                    }
                };
            }
        };
    }
}
