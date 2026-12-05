<?php

/*
 * This file is part of dpi/graph-sql-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Doctrine;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Dpi\Graph\Adapter;

/**
 * Builds a SqlAdapter from mysql://, postgresql://, sqlite:// and the other
 * Doctrine DBAL URLs.
 */
#[Adapter\Factory\AsGraphAdapter('SQL (Doctrine DBAL)', ['mysql', 'postgresql', 'postgres', 'pgsql', 'sqlite'], 'sqlite:///path/to/graph.db', packages: ['doctrine/dbal' => DriverManager::class])]
final class SqlAdapterFactory implements Adapter\Factory\GraphAdapterFactoryInterface
{
    /**
     * DSN scheme => DBAL driver.
     */
    private const DRIVERS = ['mysql' => 'pdo_mysql', 'postgres' => 'pdo_pgsql', 'postgresql' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite'];

    public function create(Adapter\Factory\Dsn $dsn): SqlAdapter
    {
        return new SqlAdapter(DriverManager::getConnection((new DsnParser(self::DRIVERS))->parse($dsn->getOriginalDsn())));
    }

    public function supports(Adapter\Factory\Dsn $dsn): bool
    {
        return isset(self::DRIVERS[$dsn->getScheme()]);
    }
}
