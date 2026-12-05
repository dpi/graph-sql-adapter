<?php

/*
 * This file is part of dpi/graph-sql-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Doctrine\Tests;

use Doctrine\DBAL\DriverManager;
use Dpi\Graph\Adapter\Bridge\Doctrine;
use Dpi\Graph\AdapterGraphStore;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Id;
use Dpi\Graph\Props;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs the whole contract with frontier loading, which must give the same
 * answers as reading the whole graph.
 */
#[Group('sql')]
final class SqlAdapterFrontierTest extends SqlAdapterTest
{
    #[\Override]
    protected function loading(): Doctrine\Loading
    {
        return Doctrine\Loading::Frontier;
    }

    /**
     * The search reads only what the query can reach.
     */
    public function testReachableReads(): void
    {
        // Rome has no outgoing edges
        $this->store->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
            from: Id\NodeId::of('ROM'),
            to: Id\NodeId::of('LON'),
        ));

        self::assertSame(1, $this->store->lastLoad()->nodes ?? null);
        self::assertSame(0, $this->store->lastLoad()?->edges);
    }

    /**
     * Frontier loading is the default without a cache.
     */
    public function testDefault(): void
    {
        $store = new AdapterGraphStore(new Doctrine\SqlAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])));
        $store->ensureSchema();
        $store->upsertNode(Id\NodeId::of('A'), Props\NodeProps::of());
        $store->upsertNode(Id\NodeId::of('B'), Props\NodeProps::of());
        $store->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
            from: Id\NodeId::of('A'),
            to: Id\NodeId::of('B'),
        ));

        // read just A, not the whole graph
        self::assertSame(1, $store->lastLoad()->nodes ?? null);
    }

    /**
     * The loading cannot be combined with the cache.
     */
    public function testWithCache(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Doctrine\SqlAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), new \Symfony\Component\Cache\Adapter\ArrayAdapter(), Doctrine\Loading::Frontier);
    }
}
