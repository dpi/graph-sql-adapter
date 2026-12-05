<?php

/*
 * This file is part of dpi/graph-sql-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Doctrine\Tests;

use Dpi\Graph\Algorithm;
use Dpi\Graph\Filter;
use Dpi\Graph\Id;
use Dpi\Graph\Node;
use Dpi\Graph\Profile;
use Dpi\Graph\Props;
use Dpi\Graph\Source;
use Dpi\Graph\Tests;
use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Runs the whole contract with the graph cache enabled, plus the rules of the
 * cache: a repeated query comes from the cache, and any write retires the
 * cached graph.
 *
 * The contract mixes writes and reads, so a stale cache fails the contract.
 */
#[Group('sql')]
final class SqlAdapterCachedTest extends SqlAdapterTest
{
    #[\Override]
    protected function cache(): CacheItemPoolInterface
    {
        // serialises like APCu/Redis would
        return new ArrayAdapter(storeSerialized: true);
    }

    /**
     * A repeated query is served from the cache.
     */
    public function testCacheHit(): void
    {
        $this->store->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
            from: Id\NodeId::of('LON'),
            to: Id\NodeId::of('VIE'),
        ));
        self::assertSame(Profile\CacheStatus::Miss, $this->store->lastLoad()?->cache);

        // same graph, different endpoints
        $this->store->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
            from: Id\NodeId::of('PAR'),
            to: Id\NodeId::of('MIL'),
        ));
        self::assertSame(Profile\CacheStatus::Hit, $this->store->lastLoad()?->cache);
    }

    /**
     * Different query shapes do not share an entry.
     */
    public function testQueryShapes(): void
    {
        $this->store->algorithm(Algorithm\CheapestPaths\CheapestPaths::class)->find(new Algorithm\CheapestPaths\CheapestPathsQuery(
            from: Id\NodeId::of('LON'),
            to: Id\NodeId::of('VIE'),
            weightProp: 'distanceKm',
        ));
        $this->store->algorithm(Algorithm\CheapestPaths\CheapestPaths::class)->find(new Algorithm\CheapestPaths\CheapestPathsQuery(
            from: Id\NodeId::of('LON'),
            to: Id\NodeId::of('VIE'),
            weightProp: 'minutes',
        ));
        // other weight column
        self::assertSame(Profile\CacheStatus::Miss, $this->store->lastLoad()?->cache);

        $this->store->algorithm(Algorithm\CheapestPaths\CheapestPaths::class)->find(new Algorithm\CheapestPaths\CheapestPathsQuery(
            from: Id\NodeId::of('LON'),
            to: Id\NodeId::of('VIE'),
            weightProp: 'distanceKm',
            filter: new Filter\PathFilter(edges: [Filter\Condition::eq('open', true)]),
        ));
        // other filter
        $load = $this->store->lastLoad();
        self::assertSame(Profile\CacheStatus::Miss, $load?->cache);

        $this->store->algorithm(Algorithm\CheapestPaths\CheapestPaths::class)->find(new Algorithm\CheapestPaths\CheapestPathsQuery(
            from: Id\NodeId::of('LON'),
            to: Id\NodeId::of('VIE'),
            weightProp: 'distanceKm',
            filter: new Filter\PathFilter(edges: [Filter\Condition::eq('open', true)]),
        ));
        self::assertSame(Profile\CacheStatus::Hit, $this->store->lastLoad()?->cache);
    }

    /**
     * Every kind of write retires the cache.
     */
    public function testWritesRetire(): void
    {
        $writes = [
            'connect' => fn () => $this->store->connect(Id\NodeId::of('MUC'), Id\NodeId::of('PRG'), Props\EdgeProps::of(['open' => true])),
            'upsertNode' => fn () => $this->store->upsertNode(Id\NodeId::of('ZRH'), Props\NodeProps::of(['closed' => false])),
            'import' => fn () => $this->store->import(Node\Nodes::fromArray(['ZZZ' => []]), Tests\Fixture\Edges::of([['LON', 'ZZZ']])),
            'disconnect' => fn () => $this->store->disconnect(Id\NodeId::of('LON'), Id\NodeId::of('ZZZ')),
            'deleteNode' => fn () => $this->store->deleteNode(Id\NodeId::of('ZZZ')),
            'reset' => fn () => $this->store->reset(),
        ];

        foreach ($writes as $name => $write) {
            $this->store->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
                from: Id\NodeId::of('LON'),
                to: Id\NodeId::of('VIE'),
            ));
            $this->store->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
                from: Id\NodeId::of('LON'),
                to: Id\NodeId::of('VIE'),
            ));
            self::assertSame(Profile\CacheStatus::Hit, $this->store->lastLoad()?->cache, "before {$name}");

            $write();
            $this->store->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
                from: Id\NodeId::of('LON'),
                to: Id\NodeId::of('VIE'),
            ));
            self::assertSame(Profile\CacheStatus::Miss, $this->store->lastLoad()?->cache, "after {$name}");
        }
    }

    /**
     * A cached answer reflects the write that retired the cached answer.
     */
    public function testReadAfterWrite(): void
    {
        $filter = Source\DemoData::passable();
        self::assertSame(Id\NodeId::list(['LON', 'BRU', 'AMS', 'BER', 'PRG', 'VIE']), $this->store->algorithm(Algorithm\CheapestPaths\CheapestPaths::class)->find(new Algorithm\CheapestPaths\CheapestPathsQuery(
            from: Id\NodeId::of('LON'),
            to: Id\NodeId::of('VIE'),
            weightProp: 'distanceKm',
            filter: $filter,
        ))[0]->ids());

        // reopen the closed edge
        $this->store->connect(Id\NodeId::of('MUC'), Id\NodeId::of('PRG'), Props\EdgeProps::of(['open' => true]));
        $best = $this->store->algorithm(Algorithm\CheapestPaths\CheapestPaths::class)->find(new Algorithm\CheapestPaths\CheapestPathsQuery(
            from: Id\NodeId::of('LON'),
            to: Id\NodeId::of('VIE'),
            weightProp: 'distanceKm',
            filter: $filter,
        ))[0];
        self::assertSame(Id\NodeId::list(['LON', 'BRU', 'FRA', 'MUC', 'PRG', 'VIE']), $best->ids());
    }
}
