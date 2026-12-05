<?php

/*
 * This file is part of dpi/graph-sql-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Doctrine;

/**
 * How SqlAdapter gets the graph a search runs on.
 */
enum Loading: string
{
    /**
     * Reads every node and edge, optionally through a cache.
     *
     * The cost grows with the size of the whole graph, but Full always takes
     * exactly two queries. Full works best with a cache, or when queries reach
     * most of the graph.
     */
    case Full = 'full';

    /**
     * Reads only the neighbourhood that the query can reach, with one plain
     * `WHERE from_id IN (...)` query per hop.
     *
     * The default.
     *
     * The cost depends on how far the query reaches, not on the graph size. So
     * Frontier is fastest on large graphs with locality (where edges mostly
     * join nearby nodes). On a dense graph, where a few hops reach every node,
     * Frontier costs about the same as Full (measured: 1-1.4x), plus one round
     * trip per hop. The round trips matter when the database is far from the
     * app.
     */
    case Frontier = 'frontier';

    /**
     * Reads the same neighbourhood as Frontier, in one recursive CTE query
     * instead of one query per hop.
     *
     * Saves round trips, so Recursive pays off when the database is far from
     * the app. Needs WITH RECURSIVE (SQLite 3.8.3, MySQL 8, MariaDB 10.2, any
     * supported PostgreSQL).
     */
    case Recursive = 'recursive';
}
