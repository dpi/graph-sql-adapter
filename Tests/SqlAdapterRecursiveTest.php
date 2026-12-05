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
use Dpi\Graph\Algorithm;
use Dpi\Graph\Id;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs the whole contract with recursive loading (one recursive CTE), which
 * must give the same answers as the other loading strategies.
 */
#[Group('sql')]
final class SqlAdapterRecursiveTest extends SqlAdapterTest
{
    #[\Override]
    protected function loading(): Doctrine\Loading
    {
        return Doctrine\Loading::Recursive;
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

        // Reads the three roads of Berlin, not the roads of the cities those
        // roads reach.
        $this->store->algorithm(Algorithm\Reachable\Reachable::class)->find(new Algorithm\Reachable\ReachableQuery(
            from: Id\NodeId::of('BER'),
            maxHops: 1,
        ));
        $load = $this->store->lastLoad();
        self::assertNotNull($load);
        self::assertSame([4, 3], [$load->nodes, $load->edges]);
    }

    /**
     * The loading cannot be combined with the cache.
     */
    public function testWithCache(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Doctrine\SqlAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), new \Symfony\Component\Cache\Adapter\ArrayAdapter(), Doctrine\Loading::Recursive);
    }
}
