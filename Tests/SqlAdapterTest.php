<?php

/*
 * This file is part of dpi/graph-sql-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Doctrine\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\Doctrine;
use Dpi\Graph\AdapterGraphStore;
use Dpi\Graph\Id;
use Dpi\Graph\Props;
use Dpi\Graph\Tests;
use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Runs the contract on the database at GRAPH_TEST_DATABASE_URL (the MariaDB of
 * the compose stack by default):
 *   GRAPH_TEST_DATABASE_URL='sqlite:///:memory:' vendor/bin/phpunit
 *   GRAPH_TEST_DATABASE_URL='postgresql://app:secret@127.0.0.1:5432/app' vendor/bin/phpunit
 * Each test class uses tables in a separate namespace (graph_test_<hex>_*),
 * dropped when the class is done.
 */
#[Group('sql')]
class SqlAdapterTest extends Tests\Contract\AbstractGraphAdapterContract
{
    protected function cache(): ?CacheItemPoolInterface
    {
        return null;
    }

    protected function loading(): Doctrine\Loading
    {
        return Doctrine\Loading::Full;
    }

    #[\Override]
    final protected function createAdapter(): Adapter\GraphAdapterInterface
    {
        return new Doctrine\SqlAdapter(self::connection(), $this->cache(), $this->loading());
    }

    private static function connection(): Connection
    {
        $url = Tests\Env::require('GRAPH_TEST_DATABASE_URL');
        $params = (new DsnParser([
            'mysql' => 'pdo_mysql',
            'mariadb' => 'pdo_mysql',
            'postgres' => 'pdo_pgsql',
            'postgresql' => 'pdo_pgsql',
            'sqlite' => 'pdo_sqlite',
        ]))->parse($url);

        return DriverManager::getConnection($params);
    }

    /**
     * Tables from the layout before nodes had keys are dropped and made again.
     */
    final public function testSchemaUpgrade(): void
    {
        $namespace = static::$namespace . '_old';
        $db = self::connection();
        $adapter = new AdapterGraphStore(new Doctrine\SqlAdapter($db)->withNamespace($namespace));
        $adapter->drop();
        $db->executeStatement("CREATE TABLE graph_{$namespace}_nodes (id VARCHAR(100) NOT NULL PRIMARY KEY, props TEXT)");
        $db->executeStatement("INSERT INTO graph_{$namespace}_nodes (id, props) VALUES ('LON', '{}')");

        try {
            $adapter->ensureSchema();
            self::assertNull($adapter->loadNode(Id\NodeId::of('LON')));
            $adapter->upsertNode(Id\NodeId::of('LON'), Props\NodeProps::of(['name' => 'London']));
            self::assertSame('London', $adapter->loadNode(Id\NodeId::of('LON'))?->props['name']);
        } finally {
            $adapter->drop();
        }
    }
}
