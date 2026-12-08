<?php

/*
 * This file is part of dpi/graph-sql-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Dpi\Graph\Adapter;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Filter;
use Dpi\Graph\Filter\Terminals;
use Dpi\Graph\Id;
use Dpi\Graph\Node;
use Dpi\Graph\Profile;
use Dpi\Graph\Props;
use Dpi\Graph\Support;
use Dpi\Graph\Traversal;
use Dpi\Graph\Traversal\Path;
use Psr\Cache\CacheItemPoolInterface;

use function Safe\preg_replace_callback;

use Symfony\Component\Stopwatch\Stopwatch;

/**
 * SQL adapter.
 *
 * A GraphAdapterInterface for relational databases that Doctrine DBAL supports
 * (MySQL, MariaDB, PostgreSQL, SQLite), with no extensions or extra services.
 *
 * Properties are a JSON column. A path search loads a compact copy of what the
 * query can reach (CompactGraph) and searches in PHP, so results are identical
 * on every database.
 *
 * @phpstan-import-type EdgeRow from Adapter\Query\EdgeQuery
 */
final class SqlAdapter implements Adapter\GraphAdapterInterface, Adapter\Profile\LoadReporterInterface, Adapter\Storage\NodeFactoryAwareInterface, Adapter\Storage\PropsFactoryAwareInterface, Algorithm\Search\Source\SearchSourceInterface
{
    use Adapter\Storage\IdPropertyTrait;
    use Adapter\Storage\NodeFactoryAwareTrait;
    use Adapter\Storage\PropsFactoryAwareTrait;
    use Algorithm\AlgorithmProviderTrait;

    // Versioned keys never go stale. The TTL only lets old keys expire.
    private const CACHE_TTL = 86400;
    // 500 rows x 3 columns stays far below the 65535 bound-parameter limit.
    private const IMPORT_CHUNK = 500;
    private const IN_CHUNK = 1000;

    /**
     * The columns with camelCase names.
     *
     * Every statement quotes these names (see sql()).
     */
    private const COLUMNS = ['nodeKey', 'qualifiedId', 'fromKey', 'toKey', 'pathId'];

    /**
     * @var array<string, string>
     *   each of COLUMNS, quoted for the platform
     */
    private array $quoted = [];

    /**
     * @var array<string, string>
     *   each statement given to sql() => the statement with the columns quoted
     */
    private array $statements = [];

    /**
     * The pattern for a namespace.
     *
     * A namespace is lower case, because PostgreSQL folds unquoted names to
     * lower case. A namespace is also short enough that the longest name built
     * from the namespace, the index graph_<namespace>_saved_path_steps_node,
     * fits the PostgreSQL limit of 63 characters.
     */
    public const NAMESPACE_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';
    private const NAMESPACE_RULE = 'a lower-case letter then up to 31 lower-case letters, digits or underscores';

    private ?Profile\GraphLoad $lastLoad = null;

    private readonly Loading $loading;

    /**
     * The table names: graph_<name> in the default namespace, and
     * graph_<namespace>_<name> in any other namespace.
     */
    private readonly string $nodeTable;
    private readonly string $edgeTable;
    private readonly string $pathTable;
    private readonly string $stepTable;
    private readonly string $metaTable;
    private readonly string $prefix;

    /**
     * @param CacheItemPoolInterface|null $cache
     *   when set, the loaded graph is cached in this pool. Entries are
     *   versioned, so nothing needs invalidating: each write increments a
     *   one-row counter in graph_meta.
     * @param Loading|null $loading
     *   null means Frontier, or Full when a cache is given (because a cache
     *   stores the whole graph)
     * @param string|null $namespace
     *   see withNamespace()
     */
    public function __construct(
        private readonly Connection $db,
        private readonly ?CacheItemPoolInterface $cache = null,
        ?Loading $loading = null,
        private readonly ?string $namespace = null,
    ) {
        $this->loading = $loading ?? (null !== $cache ? Loading::Full : Loading::Frontier);
        $this->prefix = 'graph_' . (null === Adapter\Storage\GraphNamespace::check($namespace, self::NAMESPACE_PATTERN, self::NAMESPACE_RULE) ? '' : $namespace . '_');
        $this->nodeTable = $this->prefix . 'nodes';
        $this->edgeTable = $this->prefix . 'edges';
        $this->pathTable = $this->prefix . 'saved_paths';
        $this->stepTable = $this->prefix . 'saved_path_steps';
        $this->metaTable = $this->prefix . 'meta';

        if (Loading::Full !== $this->loading && null !== $cache) {
            throw new \InvalidArgumentException("The graph cache holds the whole graph; it cannot be combined with {$this->loading->value} loading");
        }
    }

    /**
     * First drops tables from the layout before nodes had keys (a nodes table
     * without nodeKey).
     *
     * A graph in those tables cannot be read, and is loaded again from the
     * graph sources.
     */
    public function ensureSchema(): void
    {
        // The default MySQL collations are case-insensitive, so 'a' would equal
        // 'A'. Ids are case-sensitive in FalkorDB, so make ids case-sensitive
        // here too.
        $collation = $this->db->getDatabasePlatform() instanceof AbstractMySQLPlatform ? 'utf8mb4_bin' : null;
        $manager = $this->db->createSchemaManager();
        if ($manager->tablesExist([$this->nodeTable]) && !in_array('nodeKey', array_map(static fn (Column $column): string => $column->getObjectName()->getIdentifier()->getValue(), $manager->introspectTableColumnsByUnquotedName($this->nodeTable)), true)) {
            $this->drop();
        }

        $tables = [
            $this->nodeTable => Table::editor()
                ->setUnquotedName($this->nodeTable)
                ->setColumns(self::keyColumn('nodeKey', autoincrement: true), self::idColumn('qualifiedId', $collation, 255), self::column('props', Types::JSON))
                ->addPrimaryKeyConstraint(self::primaryKey('nodeKey'))
                ->addIndex(Index::editor()->setUnquotedName($this->prefix . 'nodes_qualified_id')->setType(IndexType::UNIQUE)->setQuotedColumnNames('qualifiedId')),
            $this->edgeTable => Table::editor()
                ->setUnquotedName($this->edgeTable)
                ->setColumns(self::keyColumn('fromKey'), self::keyColumn('toKey'), self::column('props', Types::JSON))
                ->addPrimaryKeyConstraint(self::primaryKey('fromKey', 'toKey'))
                ->addIndex(Index::editor()->setUnquotedName($this->prefix . 'edges_to_key')->setQuotedColumnNames('toKey'))
                ->addForeignKeyConstraint(self::references('fromKey', $this->nodeTable, 'nodeKey'))
                ->addForeignKeyConstraint(self::references('toKey', $this->nodeTable, 'nodeKey')),
            $this->pathTable => Table::editor()
                ->setUnquotedName($this->pathTable)
                ->setColumns(self::idColumn('id', $collation), self::column('props', Types::JSON))
                ->addPrimaryKeyConstraint(self::primaryKey('id')),
            $this->stepTable => Table::editor()
                ->setUnquotedName($this->stepTable)
                ->setColumns(self::idColumn('pathId', $collation), self::column('seq', Types::INTEGER), self::keyColumn('nodeKey'))
                ->addPrimaryKeyConstraint(self::primaryKey('pathId', 'seq'))
                // deleteNode() uses this index.
                ->addIndex(Index::editor()->setUnquotedName($this->prefix . 'saved_path_steps_node')->setQuotedColumnNames('nodeKey'))
                ->addForeignKeyConstraint(self::references('pathId', $this->pathTable, 'id', ReferentialAction::CASCADE))
                ->addForeignKeyConstraint(self::references('nodeKey', $this->nodeTable, 'nodeKey')),
            $this->metaTable => Table::editor()
                ->setUnquotedName($this->metaTable)
                ->setColumns(self::column('id', Types::SMALLINT), self::column('version', Types::BIGINT))
                ->addPrimaryKeyConstraint(self::primaryKey('id')),
        ];

        foreach ($tables as $name => $table) {
            if (!$manager->tablesExist([$name])) {
                $manager->createTable($table->create());
            }
        }

        if (0 === Support\Value::int($this->db->fetchOne($this->sql('SELECT COUNT(*) FROM ' . $this->metaTable)))) {
            $this->db->insert($this->metaTable, $this->columns(['id' => 1, 'version' => 1]));
        }
    }

    /**
     * @param non-empty-string $name
     * @param non-empty-string|null $collation
     */
    private static function idColumn(string $name, ?string $collation, int $length = 100): Column
    {
        return Column::editor()->setQuotedName($name)->setTypeName(Types::STRING)->setLength($length)->setCollation($collation)->create();
    }

    /**
     * A column for a node key, or for a reference to a node key.
     *
     * @param non-empty-string $name
     */
    private static function keyColumn(string $name, bool $autoincrement = false): Column
    {
        return Column::editor()->setQuotedName($name)->setTypeName(Types::BIGINT)->setAutoincrement($autoincrement)->create();
    }

    /**
     * @param non-empty-string $name
     */
    private static function column(string $name, string $type): Column
    {
        return Column::editor()->setQuotedName($name)->setTypeName($type)->create();
    }

    /**
     * @param non-empty-string $first
     * @param non-empty-string ...$more
     */
    private static function primaryKey(string $first, string ...$more): PrimaryKeyConstraint
    {
        return PrimaryKeyConstraint::editor()->setQuotedColumnNames($first, ...$more)->create();
    }

    /**
     * @param non-empty-string $column
     * @param non-empty-string $table
     * @param non-empty-string $referenced
     */
    private static function references(string $column, string $table, string $referenced, ReferentialAction $onDelete = ReferentialAction::NO_ACTION): ForeignKeyConstraint
    {
        return ForeignKeyConstraint::editor()
            ->setQuotedReferencingColumnNames($column)->setUnquotedReferencedTableName($table)->setQuotedReferencedColumnNames($referenced)->setOnDeleteAction($onDelete)->create();
    }

    public function reset(): void
    {
        $this->db->transactional(function (Connection $db): void {
            foreach ([$this->stepTable, $this->pathTable, $this->edgeTable, $this->nodeTable] as $table) {
                $db->executeStatement($this->sql("DELETE FROM {$table}"));
            }
            $this->bumpVersion();
        });
    }

    /**
     * The table names of a namespace start with graph_<namespace>_.
     */
    #[\NoDiscard]
    public function withNamespace(?string $namespace): static
    {
        return new self(
            db: $this->db,
            cache: $this->cache,
            loading: $this->loading,
            namespace: $namespace,
        )
            |> $this->keepPropsFactory(...)
            |> $this->keepNodeFactory(...)
            |> $this->keepIdProperty(...);
    }

    public function acceptsNamespace(string $namespace): bool
    {
        return 1 === preg_match(self::NAMESPACE_PATTERN, $namespace);
    }

    /**
     * Lists the namespaces that have a graph_<namespace>_nodes table.
     */
    public function namespaces(): array
    {
        return Adapter\Storage\GraphNamespace::extract(
            array_map(static fn (OptionallyQualifiedName $name): string => strtolower($name->getUnqualifiedName()->getValue()), $this->db->createSchemaManager()->introspectTableNames()),
            '/^graph_(.+)_nodes$/',
            self::NAMESPACE_PATTERN,
        );
    }

    /**
     * A table that does not exist counts as zero rows.
     */
    public function counts(): Adapter\GraphCounts
    {
        $count = fn (string $table): int => $this->db->createSchemaManager()->tablesExist([$table])
            ? max(0, Support\Value::int($this->db->fetchOne($this->sql('SELECT COUNT(*) FROM ' . $table))))
            : 0;

        return Adapter\GraphCounts::lazy(fn (): int => $count($this->nodeTable), fn (): int => $count($this->edgeTable));
    }

    public function drop(): void
    {
        $manager = $this->db->createSchemaManager();
        foreach ([$this->stepTable, $this->pathTable, $this->edgeTable, $this->nodeTable, $this->metaTable] as $table) {
            if ($manager->tablesExist([$table])) {
                $manager->dropTable($table);
            }
        }
    }

    public function upsertNode(Id\NodeId $nodeId, Props\NodePropsInterface $props): void
    {
        $id = $this->storageIds()->qualified($nodeId);
        $this->write(function () use ($id, $props): void {
            $existing = $this->db->fetchAssociative($this->sql('SELECT nodeKey, props FROM ' . $this->nodeTable . ' WHERE qualifiedId = ?'), [$id]);
            if (false === $existing) {
                $this->db->insert($this->nodeTable, $this->columns(['qualifiedId' => $id, 'props' => $this->encode($props->toArray())]));
            } else {
                $this->db->update($this->nodeTable, $this->columns(['props' => $this->encode(array_replace($this->decode($existing['props']), $props->toArray()))]), $this->columns(['nodeKey' => $existing['nodeKey']]));
            }
            $this->bumpVersion();
        });
    }

    public function loadNode(Id\NodeId $nodeId): ?Node\NodeWithProps
    {
        $id = $this->storageIds()->qualified($nodeId);
        $nodes = $this->fetchNodes([$id]);

        return isset($nodes[$id]) ? $this->nodeOf($id, $nodes[$id]) : null;
    }

    /**
     * The SQL query applies the ids and the order, and also the offset and
     * limit when there are no tests.
     *
     * Properties are JSON, so property tests run in PHP as the rows are read
     * (NodeQuery::select()). Edge tests run through edges(), one chunk of nodes
     * at a time.
     */
    public function nodes(?Filter\Criteria\NodeCriteriaInterface $criteria = null): iterable
    {
        $query = Adapter\Query\NodeQuery::of($criteria, $this->storageIds());
        $platform = $this->db->getDatabasePlatform();
        // The PostgreSQL collation may not compare bytes. MySQL ids use
        // utf8mb4_bin, and SQLite ids use BINARY.
        $order = $query->ordered() ? ' ORDER BY qualifiedId' . ($platform instanceof PostgreSQLPlatform ? ' COLLATE "C"' : '') : '';

        if (null === $query->ids) {
            $paged = $query->pagedInStorage();
            $sql = 'SELECT qualifiedId AS id, props FROM ' . $this->nodeTable . $order;
            $sql = $paged ? $platform->modifyLimitQuery($sql, $query->limit, $query->offset ?? 0) : $sql;
            if (!$query->selects($paged)) {
                // PHP has nothing to do: yield each row as read, without
                // NodeQuery::select().
                foreach ($this->db->iterateAssociative($this->sql($sql)) as $row) {
                    $node = $this->nodeOf(Support\Value::string($row['id']), $this->decode($row['props']), $query->class);

                    yield $node->node => $node->props;
                }

                return;
            }
            $rows = $this->nodeRows([$sql]);
        } else {
            $paged = false;
            $chunks = array_chunk($query->sort($query->ids), self::IN_CHUNK);
            $rows = $this->nodeRows(array_map(fn (array $chunk): array => ['SELECT qualifiedId AS id, props FROM ' . $this->nodeTable . ' WHERE qualifiedId IN (?)' . $order, [$chunk], [ArrayParameterType::STRING]], $chunks));
        }

        foreach ($query->select($rows, $paged, $this->edges(...)) as $id => $props) {
            $node = $this->nodeOf($id, $props, $query->class);

            yield $node->node => $node->props;
        }
    }

    /**
     * Yields the nodes that each query reads, running one query after another.
     *
     * @param list<string|array{0: string, 1: list<mixed>, 2: list<ArrayParameterType>}> $queries
     *   SQL, or SQL with parameters and types
     *
     * @return \Generator<string, array<string,mixed>>
     *   qualified id => properties
     */
    private function nodeRows(array $queries): \Generator
    {
        foreach ($queries as $query) {
            [$sql, $params, $types] = is_string($query) ? [$query, [], []] : $query;
            foreach ($this->db->iterateAssociative($this->sql($sql), $params, $types) as $row) {
                yield Support\Value::string($row['id']) => $this->decode($row['props']);
            }
        }
    }

    public function deleteNode(Id\NodeId $nodeId): bool
    {
        $id = $this->storageIds()->qualified($nodeId);
        $deleted = false;
        $this->write(function () use ($id, $nodeId, &$deleted): void {
            $key = $this->keys([$id])[$id] ?? null;
            if (null === $key) {
                return;
            }
            $pathId = $this->db->fetchOne($this->sql('SELECT pathId FROM ' . $this->stepTable . ' WHERE nodeKey = ?'), [$key]);
            if (false !== $pathId) {
                throw new \InvalidArgumentException("Node '{$nodeId}' is on saved path '" . Support\Value::string($pathId) . "'");
            }

            // Two statements rather than `fromKey = ? OR toKey = ?`, so that
            // each statement uses a separate index.
            $this->db->delete($this->edgeTable, $this->columns(['fromKey' => $key]));
            $this->db->delete($this->edgeTable, $this->columns(['toKey' => $key]));
            $deleted = $this->db->delete($this->nodeTable, $this->columns(['nodeKey' => $key])) > 0;
            if ($deleted) {
                $this->bumpVersion();
            }
        });

        return $deleted;
    }

    public function connect(Id\NodeId $fromId, Id\NodeId $toId, Props\EdgePropsInterface $props): void
    {
        [$from, $to] = $this->storageIds()->qualifiedList($fromId, $toId);
        $this->write(function () use ($from, $to, $fromId, $toId, $props): void {
            $keys = $this->keys([$from, $to]);
            if (!isset($keys[$from], $keys[$to])) {
                throw new \InvalidArgumentException("Unknown node: {$fromId} or {$toId}");
            }
            $this->mergeRow($this->edgeTable, ['fromKey' => $keys[$from], 'toKey' => $keys[$to]], $props->toArray());
            $this->bumpVersion();
        });
    }

    /**
     * The SQL query applies the ids, the start nodes or the end nodes.
     *
     * The query finds the start nodes of the ids, the start nodes, or the end
     * nodes through the qualified id index, and then the edges through the
     * primary key or the toKey index. The query also applies the order, and the
     * offset and limit when nothing else is tested. Everything else is tested
     * in PHP as the rows are read (EdgeQuery::select()).
     */
    public function edges(?Filter\Criteria\EdgeCriteriaInterface $criteria = null): iterable
    {
        $query = Adapter\Query\EdgeQuery::of($criteria, $this->storageIds(), $this->propsFactory());
        if ($query->none()) {
            return;
        }
        $platform = $this->db->getDatabasePlatform();
        // The PostgreSQL collation may not compare bytes. MySQL ids use
        // utf8mb4_bin, and SQLite ids use BINARY.
        $collate = $platform instanceof PostgreSQLPlatform ? ' COLLATE "C"' : '';
        $order = $query->ordered() ? " ORDER BY f.qualifiedId{$collate}, t.qualifiedId{$collate}" : '';
        $select = $this->edgeSelect(true);

        [$column, $keys] = match (true) {
            null !== $query->ids => ['f.qualifiedId', array_column($query->ids, 0) |> array_unique(...) |> array_values(...)],
            null !== $query->from => ['f.qualifiedId', $query->from],
            null !== $query->to => ['t.qualifiedId', $query->to],
            default => [null, []],
        };
        if (null === $column) {
            $paged = $query->pagedInStorage();
            $sql = $paged ? $platform->modifyLimitQuery($select . $order, $query->limit, $query->offset ?? 0) : $select . $order;
            if (!$query->selects($paged)) {
                // PHP has nothing to do: yield each row as read, without
                // EdgeQuery::select().
                foreach ($this->db->iterateAssociative($this->sql($sql)) as $row) {
                    $edge = $this->storageIds()->edge(Support\Value::string($row['from_id']), Support\Value::string($row['to_id']));
                    yield $edge => $this->edgePropsOf($edge, $this->decode($row['props']));
                }

                return;
            }
            $rows = $this->edgeRows([$sql]);
        } else {
            $paged = false;
            $sorted = $query->ordered() ? $this->sortedKeys($keys) : $keys;
            $rows = $this->edgeRows(array_map(static fn (array $chunk): array => [$select . " WHERE {$column} IN (?)" . $order, [$chunk], [ArrayParameterType::STRING]], array_chunk($sorted, self::IN_CHUNK)));
            if ('t.qualifiedId' === $column && $query->ordered()) {
                // Chunks read by end node are not in order of start node, so
                // sort the rows.
                $rows = $query->sort(iterator_to_array($rows, false));
            }
        }

        yield from $query->select($rows, $paged);
    }

    /**
     * @param list<string> $keys
     *
     * @return list<string>
     *   sorted, comparing bytes
     */
    private function sortedKeys(array $keys): array
    {
        usort($keys, strcmp(...));

        return $keys;
    }

    /**
     * Yields the edges that each query reads, running one query after another.
     *
     * @param list<string|array{0: string, 1: list<mixed>, 2: list<ArrayParameterType>}> $queries
     *   SQL, or SQL with parameters and types
     *
     * @return \Generator<int, EdgeRow>
     *   [from, to, properties]
     */
    private function edgeRows(array $queries): \Generator
    {
        foreach ($queries as $query) {
            [$sql, $params, $types] = is_string($query) ? [$query, [], []] : $query;
            foreach ($this->db->iterateAssociative($this->sql($sql), $params, $types) as $row) {
                yield [Support\Value::string($row['from_id']), Support\Value::string($row['to_id']), $this->decode($row['props'])];
            }
        }
    }

    public function disconnect(Id\NodeId $fromId, Id\NodeId $toId): bool
    {
        [$from, $to] = $this->storageIds()->qualifiedList($fromId, $toId);
        $deleted = false;
        $this->write(function () use ($from, $to, &$deleted): void {
            $keys = $this->keys([$from, $to]);
            $deleted = isset($keys[$from], $keys[$to]) && $this->db->delete($this->edgeTable, $this->columns(['fromKey' => $keys[$from], 'toKey' => $keys[$to]])) > 0;
            if ($deleted) {
                $this->bumpVersion();
            }
        });

        return $deleted;
    }

    public function savePath(Id\PathId $pathId, array $nodeIds, Props\Props $props): void
    {
        $id = $pathId->value;
        $nodeIds = $this->storageIds()->qualifiedList(...$nodeIds);
        $this->write(function () use ($id, $nodeIds, $props): void {
            $keys = $this->keys($nodeIds);
            if (count($keys) !== count(array_unique($nodeIds))) {
                throw new \InvalidArgumentException('Unknown node in path');
            }

            $this->mergeRow($this->pathTable, ['id' => $id], $props->toArray());
            $this->db->delete($this->stepTable, $this->columns(['pathId' => $id]));
            foreach (array_chunk($nodeIds, self::IMPORT_CHUNK, true) as $chunk) {
                $this->insertMany($this->stepTable, ['pathId', 'seq', 'nodeKey'], array_map(static fn (int $seq, string $nodeId): array => [$id, $seq, $keys[$nodeId]], array_keys($chunk), $chunk));
            }
        });
    }

    /**
     * Reads the path, then the path steps in one query: the node of each step,
     * and the edge (if any) from that node to the node of the next step, found
     * through the primary key of the edges table.
     */
    public function loadPath(Id\PathId $pathId): ?Traversal\SavedPath
    {
        $id = $pathId->value;
        $row = $this->db->fetchAssociative($this->sql('SELECT props FROM ' . $this->pathTable . ' WHERE id = ?'), [$id]);
        if (false === $row) {
            return null;
        }

        $steps = $this->db->fetchAllNumeric(
            $this->sql('SELECT n.qualifiedId, n.props, e.props FROM ' . $this->stepTable . ' s'
                . ' JOIN ' . $this->nodeTable . ' n ON n.nodeKey = s.nodeKey'
                . ' LEFT JOIN ' . $this->stepTable . ' s2 ON s2.pathId = s.pathId AND s2.seq = s.seq + 1'
                . ' LEFT JOIN ' . $this->edgeTable . ' e ON e.fromKey = s.nodeKey AND e.toKey = s2.nodeKey'
                . ' WHERE s.pathId = ? ORDER BY s.seq'),
            [$id],
        );
        $ids = array_map(static fn (array $step): string => Support\Value::string($step[0]), $steps);
        $edges = [];
        foreach ($steps as $seq => $step) {
            if (null !== $step[2] && isset($ids[$seq + 1])) {
                $edges["{$ids[$seq]}\0{$ids[$seq + 1]}"] = $this->decode($step[2]);
            }
        }

        return new Traversal\SavedPath(
            $pathId,
            Props\Props::of($this->decode($row['props'])),
            array_map(fn (array $step): Node\NodeWithProps => $this->nodeOf(Support\Value::string($step[0]), $this->decode($step[1])), $steps),
            $this->pathEdges($ids, $edges),
        );
    }

    public function paths(): iterable
    {
        $steps = [];
        foreach ($this->db->iterateAssociative($this->sql('SELECT s.pathId, n.qualifiedId FROM ' . $this->stepTable . ' s JOIN ' . $this->nodeTable . ' n ON n.nodeKey = s.nodeKey ORDER BY s.seq')) as $step) {
            $steps[Support\Value::string($step['pathId'])][] = Support\Value::string($step['qualifiedId']);
        }
        foreach ($this->db->iterateAssociative($this->sql('SELECT id, props FROM ' . $this->pathTable)) as $path) {
            $id = Support\Value::string($path['id']);

            yield $this->storageIds()->path($id, $steps[$id] ?? [], $this->decode($path['props']));
        }
    }

    public function deletePath(Id\PathId $pathId): bool
    {
        $id = $pathId->value;
        $deleted = false;
        $this->write(function () use ($id, &$deleted): void {
            // Not left to the cascade, because SQLite enforces foreign keys
            // only when asked to.
            $this->db->delete($this->stepTable, $this->columns(['pathId' => $id]));
            $deleted = $this->db->delete($this->pathTable, $this->columns(['id' => $id])) > 0;
        });

        return $deleted;
    }

    public function import(iterable $nodes, iterable $edges): void
    {
        $this->db->transactional(function () use ($nodes, $edges): void {
            foreach (self::chunked($this->storageIds()->nodes($nodes), self::IMPORT_CHUNK) as $chunk) {
                $this->importNodes($chunk);
            }
            foreach (self::chunked($this->storageIds()->edges($edges), self::IMPORT_CHUNK) as $chunk) {
                $this->importEdges($chunk);
            }
            $this->bumpVersion();
        });
    }

    /**
     * Loading::Full reads the whole graph once (and caches the graph when a
     * cache is set), Loading::Frontier reads one hop per query, and
     * Loading::Recursive reads a radius per query.
     */
    public function explore(string $from, int $maxHops, Algorithm\Search\SearchScope $scope): Algorithm\Search\Exploration\ExplorationInterface
    {
        return match ($this->loading) {
            Loading::Full => new Algorithm\Search\Exploration\WholeGraphExploration($maxHops, $this->graph($scope), $this->routeData(...)),
            Loading::Recursive => new Algorithm\Search\Exploration\RadiusExploration($maxHops, fn (int $radius): Algorithm\Search\Graph\CompactGraph => $this->recursiveNeighbourhood($from, $radius, $scope), $this->routeData(...)),
            Loading::Frontier => new Algorithm\Search\Exploration\FrontierExploration(
                $from,
                $maxHops,
                $scope,
                $this->startProps(...),
                $this->step(...),
                $this->fetchNodes(...),
                $this->routeData(...),
                function (Algorithm\Search\Graph\CompactGraph $graph, float $ms): void {
                    $this->lastLoad = new Profile\GraphLoad($ms, $graph->nodeCount(), $graph->edgeCount());
                },
            ),
        };
    }

    protected function algorithms(): Algorithm\Algorithms
    {
        return new Algorithm\DefaultAlgorithms($this, $this, $this->storageIds())->all();
    }

    public function lastLoad(): ?Profile\GraphLoad
    {
        return $this->lastLoad;
    }

    /**
     * Returns the compact graph for a search: from the cache when possible,
     * otherwise read from the database (and then cached).
     *
     * The scope (the weight and cost, the filter, the direction and the
     * terminals) decides what is read, so the scope is part of the cache key.
     */
    private function graph(Algorithm\Search\SearchScope $scope): Algorithm\Search\Graph\CompactGraph
    {
        $load = (new Stopwatch(true))->start('load');

        if (null !== $this->cache) {
            $key = 'graph.' . sha1(serialize([$this->namespace, $this->version(), $scope]));
            $item = $this->cache->getItem($key);
            $graph = $item->isHit() ? $item->get() : null;
            if ($graph instanceof Algorithm\Search\Graph\CompactGraph) {
                $this->lastLoad = new Profile\GraphLoad($load->stop()->getDuration(), $graph->nodeCount(), $graph->edgeCount(), Profile\CacheStatus::Hit);

                return $graph;
            }
        }

        $graph = $this->read($scope);
        if (null !== $this->cache) {
            $this->cache->save($item->set($graph)->expiresAfter(self::CACHE_TTL));
        }
        $this->lastLoad = new Profile\GraphLoad($load->stop()->getDuration(), $graph->nodeCount(), $graph->edgeCount(), null === $this->cache ? Profile\CacheStatus::Disabled : Profile\CacheStatus::Miss);

        return $graph;
    }

    /**
     * Reads the graph from the database.
     *
     * The properties column is read and decoded only when the query needs a
     * property. Only the weight, the cost and the filter properties are ever
     * examined, and only while loading: nodes and edges that the filter
     * excludes are never added.
     *
     * Nodes are read in order of id (comparing bytes), and the position of each
     * node in that order is the node rank. Edges are read by the keys of the
     * edge nodes, without joining the nodes table, and sorted by the ranks of
     * the two nodes in PHP, which gives the order of sorting by the two ids in
     * SQL in a fraction of the time.
     */
    private function read(Algorithm\Search\SearchScope $scope): Algorithm\Search\Graph\CompactGraph
    {
        $graph = new Algorithm\Search\Graph\CompactGraph();
        [$filter, $terminals] = [$scope->filter, $scope->terminals];
        // The PostgreSQL collation may not compare bytes. MySQL ids use
        // utf8mb4_bin, and SQLite ids use BINARY.
        $collate = $this->db->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' COLLATE "C"' : '';

        // The nodes added, by key: the node rank, and the node ids by rank.
        $rank = $ids = [];
        $nodeProps = $scope->needsNodeProps();
        foreach ($this->db->iterateNumeric($this->sql('SELECT nodeKey, qualifiedId' . ($nodeProps ? ', props' : '') . ' FROM ' . $this->nodeTable . ' ORDER BY qualifiedId' . $collate)) as $row) {
            $id = Support\Value::string($row[1]);
            $props = $nodeProps ? [...$this->decode($row[2]), ...Adapter\Storage\StorageIds::idProps($id)] : [];
            $matches = $filter->nodeMatches($props);
            // The cached graph serves every start node.
            if ($matches || $filter->exemptStart) {
                $graph->addNode($id, startOnly: !$matches, terminal: $terminals->matches($props));
                $rank[Support\Value::int($row[0])] = count($ids);
                $ids[] = $id;
            }
        }

        // Each edge between two added nodes, by the edge position in order of
        // start node, then end node. An edge with a node that was not added is
        // skipped here, before the edge properties are decoded.
        $count = count($ids);
        $edges = [];
        $edgeProps = $scope->needsEdgeProps();
        foreach ($this->db->iterateNumeric($this->sql('SELECT fromKey, toKey' . ($edgeProps ? ', props' : '') . ' FROM ' . $this->edgeTable)) as $row) {
            $from = $rank[Support\Value::int($row[0])] ?? null;
            $to = $rank[Support\Value::int($row[1])] ?? null;
            if (null !== $from && null !== $to) {
                $edges[$from * $count + $to] = $edgeProps ? $row[2] : null;
            }
        }
        ksort($edges, \SORT_NUMERIC);

        $reverse = Traversal\Direction::In === $scope->direction;
        foreach ($edges as $position => $props) {
            [$from, $to] = [$ids[intdiv($position, $count)], $ids[$position % $count]];
            if ($reverse) {
                [$from, $to] = [$to, $from];
            }
            if ($edgeProps) {
                $graph->addEdgeOf($from, $to, $this->decode($props), $scope->weightProp, $scope->costProp, $scope->filter);
            } else {
                $graph->addEdge($from, $to);
            }
        }

        return $graph;
    }

    /**
     * Loading::Frontier, for FrontierExploration: the start node properties, or
     * null when there is no such node.
     *
     * The properties are read only when the filter tests nodes.
     *
     * @return array<string,mixed>|null
     */
    private function startProps(string $from, Algorithm\Search\SearchScope $scope): ?array
    {
        $props = [] !== $scope->filter->nodes;
        $row = $this->db->fetchAssociative($this->sql('SELECT qualifiedId' . ($props ? ', props' : '') . ' FROM ' . $this->nodeTable . ' WHERE qualifiedId = ?'), [$from]);
        if (false === $row) {
            return null;
        }

        return $props ? $this->decode($row['props']) : [];
    }

    /**
     * Loading::Frontier, for FrontierExploration: the edges leaving the nodes,
     * or with Direction::In, the edges into the nodes (through the to_id
     * index).
     *
     * @param list<string> $ids
     *
     * @return list<array{0: string, 1: string, 2: array<string,mixed>}>
     *   [near, far, edge properties]
     */
    private function step(array $ids, Algorithm\Search\SearchScope $scope): array
    {
        $edgeProps = $scope->needsEdgeProps();
        [$near, $far] = Traversal\Direction::In === $scope->direction ? ['to_id', 'from_id'] : ['from_id', 'to_id'];
        $column = ['from_id' => 'f.qualifiedId', 'to_id' => 't.qualifiedId'];

        $rows = [];
        foreach (array_chunk($ids, self::IN_CHUNK) as $chunk) {
            foreach ($this->db->iterateAssociative(
                $this->sql($this->edgeSelect($edgeProps) . " WHERE {$column[$near]} IN (?)"),
                [$chunk],
                [ArrayParameterType::STRING],
            ) as $row) {
                $rows[] = [Support\Value::string($row[$near]), Support\Value::string($row[$far]), $edgeProps ? $this->decode($row['props']) : []];
            }
        }

        return $rows;
    }

    /**
     * Loading::Recursive: reads the same part of the graph as
     * Loading::Frontier, in one query.
     *
     * A recursive CTE finds the nodes less than $radius hops away, and the
     * query returns the edges leaving those nodes.
     *
     * A CTE cannot test JSON properties portably, so the CTE walks the
     * unfiltered neighbourhood, and filters, weights and costs are applied in
     * PHP as rows are added.
     */
    private function recursiveNeighbourhood(string $from, int $radius, Algorithm\Search\SearchScope $scope): Algorithm\Search\Graph\CompactGraph
    {
        $load = (new Stopwatch(true))->start('load');
        $graph = new Algorithm\Search\Graph\CompactGraph();
        [$filter, $terminals] = [$scope->filter, $scope->terminals];
        $edgeProps = $scope->needsEdgeProps();
        $nodeProps = $scope->needsNodeProps();
        $reverse = Traversal\Direction::In === $scope->direction;
        [$near, $far] = $reverse ? ['to_id', 'from_id'] : ['from_id', 'to_id'];
        // The keys the CTE walks along, and the joined nodes. The node at the
        // far end has the properties the filter tests.
        [$nearKey, $farKey, $nearNode, $farNode] = $reverse ? ['toKey', 'fromKey', 't', 'f'] : ['fromKey', 'toKey', 'f', 't'];

        $known = $this->addStart($graph, $from, $filter) ? [$from => true] : [];

        if ([] !== $known && $radius > 0) {
            // `reach` contains a node once for each depth at which the node was
            // reached. MariaDB removes those duplicates from an `IN (subquery)`
            // by copying every result row, JSON included, into a temporary
            // table (about 13 ms of a 17 ms query at 8 hops). So on MySQL and
            // MariaDB, the ids are made distinct first and then joined. SQLite
            // is 20x slower that way, and PostgreSQL is the same speed either
            // way.
            $distinctFirst = $this->db->getDatabasePlatform() instanceof AbstractMySQLPlatform;
            // The depth limit is written into the SQL, which is safe because
            // the limit is a PHP int. As a bound string parameter, SQLite would
            // compare every depth as less than the limit (numbers sort before
            // text), and the CTE would never stop.
            $rows = $this->db->fetchAllAssociative(
                $this->sql('WITH RECURSIVE reach (nodeKey, depth) AS (
                     SELECT nodeKey, 0 FROM ' . $this->nodeTable . ' WHERE qualifiedId = ?
                     UNION
                     SELECT e.' . $farKey . ', r.depth + 1 FROM ' . $this->edgeTable . ' e JOIN reach r ON e.' . $nearKey . ' = r.nodeKey WHERE r.depth < ' . ($radius - 1) . '
                 )
                 SELECT f.qualifiedId AS from_id, t.qualifiedId AS to_id' . ($edgeProps ? ', e.props' : '') . ($nodeProps ? ", {$farNode}.props AS node_props" : '') . '
                 FROM ' . ($distinctFirst ? '(SELECT DISTINCT nodeKey FROM reach) r JOIN ' . $this->edgeTable . ' e ON e.' . $nearKey . ' = r.nodeKey' : $this->edgeTable . ' e')
                 . ' JOIN ' . $this->nodeTable . ' f ON f.nodeKey = e.fromKey JOIN ' . $this->nodeTable . ' t ON t.nodeKey = e.toKey'
                 . ($distinctFirst ? '' : ' WHERE e.' . $nearKey . ' IN (SELECT nodeKey FROM reach)') . "
                 ORDER BY {$nearNode}.qualifiedId, {$farNode}.qualifiedId"),
                [$from],
            );

            foreach ($rows as $row) {
                $to = Support\Value::string($row[$far]);
                if (isset($known[$to])) {
                    continue;
                }
                $props = $nodeProps ? [...$this->decode($row['node_props']), ...Adapter\Storage\StorageIds::idProps($to)] : [];
                if ($filter->nodeMatches($props)) {
                    $graph->addNode($to, terminal: $terminals->matches($props));
                    $known[$to] = true;
                }
            }
            foreach ($rows as $row) {
                // Skipped unless both nodes were added.
                $this->addEdge($graph, $row, $edgeProps, $scope);
            }
        }

        $this->lastLoad = new Profile\GraphLoad($load->stop()->getDuration(), $graph->nodeCount(), $graph->edgeCount());

        return $graph;
    }

    /**
     * Adds $from to the graph when $from exists, and either passes the filter
     * node conditions, or fails those conditions while the filter exempts the
     * start node.
     *
     * Returns whether $from was added.
     */
    private function addStart(Algorithm\Search\Graph\CompactGraph $graph, string $from, Filter\PathFilter $filter): bool
    {
        $row = $this->db->fetchAssociative($this->sql('SELECT qualifiedId' . ([] !== $filter->nodes ? ', props' : '') . ' FROM ' . $this->nodeTable . ' WHERE qualifiedId = ?'), [$from]);
        if (false === $row) {
            return false;
        }

        $matches = [] === $filter->nodes || $filter->nodeMatches([...$this->decode($row['props']), ...Adapter\Storage\StorageIds::idProps($from)]);
        if (!$matches && !$filter->exemptStart) {
            return false;
        }
        $graph->addNode($from, startOnly: !$matches);

        return true;
    }

    /**
     * Adds an edge row to the graph, unless the filter or a missing weight (or
     * cost) excludes the row.
     *
     * With Direction::In, the edge goes from to_id to from_id, for a search
     * that follows edges backwards.
     *
     * @param array<string,mixed> $row
     */
    private function addEdge(Algorithm\Search\Graph\CompactGraph $graph, array $row, bool $edgeProps, Algorithm\Search\SearchScope $scope): void
    {
        [$from, $to] = [Support\Value::string($row['from_id']), Support\Value::string($row['to_id'])];
        if (Traversal\Direction::In === $scope->direction) {
            [$from, $to] = [$to, $from];
        }

        if (!$edgeProps) {
            $graph->addEdge($from, $to);

            return;
        }

        $graph->addEdgeOf($from, $to, $this->decode($row['props']), $scope->weightProp, $scope->costProp, $scope->filter);
    }

    /**
     * The full data of the nodes and edges a search found, in two small
     * queries, however big the graph is.
     *
     * @param list<string> $ids
     * @param list<array{0: string, 1: string}> $edges
     */
    private function routeData(array $ids, array $edges): Algorithm\Search\Route\RouteData
    {
        $nodes = $found = [];
        foreach ($this->fetchNodes($ids) as $id => $props) {
            $nodes[$id] = $this->nodeOf($id, $props);
        }
        foreach ($this->fetchEdges($edges) as $key => $props) {
            [$from, $to] = explode("\0", $key, 2);
            $found[$key] = $this->edgeOf($from, $to, $props);
        }

        return new Algorithm\Search\Route\RouteData($nodes, $found);
    }

    /**
     * @param list<string> $ids
     *   qualified ids
     *
     * @return array<string, array<string,mixed>>
     *   qualified id => properties
     */
    private function fetchNodes(array $ids): array
    {
        $nodes = [];
        foreach (array_chunk($ids |> array_unique(...) |> array_values(...), self::IN_CHUNK) as $chunk) {
            foreach ($this->db->fetchAllAssociative($this->sql('SELECT qualifiedId, props FROM ' . $this->nodeTable . ' WHERE qualifiedId IN (?)'), [$chunk], [ArrayParameterType::STRING]) as $row) {
                $nodes[Support\Value::string($row['qualifiedId'])] = $this->decode($row['props']);
            }
        }

        return $nodes;
    }

    /**
     * Returns the keys of the nodes in $ids that exist.
     *
     * @param list<string> $ids
     *   qualified ids
     *
     * @return array<string, int>
     *   qualified id => key
     */
    private function keys(array $ids): array
    {
        $keys = [];
        foreach (array_chunk($ids |> array_unique(...) |> array_values(...), self::IN_CHUNK) as $chunk) {
            foreach ($this->db->fetchAllAssociative($this->sql('SELECT qualifiedId, nodeKey FROM ' . $this->nodeTable . ' WHERE qualifiedId IN (?)'), [$chunk], [ArrayParameterType::STRING]) as $row) {
                $keys[Support\Value::string($row['qualifiedId'])] = Support\Value::int($row['nodeKey']);
            }
        }

        return $keys;
    }

    /**
     * Returns a `SELECT` of edges from the edges table e.
     *
     * The select returns from_id and to_id, the qualified ids of the two edge
     * nodes (from the nodes joined as f and t), and, with $props, the edge
     * props.
     */
    private function edgeSelect(bool $props): string
    {
        return 'SELECT f.qualifiedId AS from_id, t.qualifiedId AS to_id' . ($props ? ', e.props' : '') . ' FROM ' . $this->edgeTable . ' e'
            . ' JOIN ' . $this->nodeTable . ' f ON f.nodeKey = e.fromKey JOIN ' . $this->nodeTable . ' t ON t.nodeKey = e.toKey';
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     *   [from, to]
     *
     * @return array<string, array<string,mixed>>
     *   "from\0to" => edge properties
     */
    private function fetchEdges(array $pairs): array
    {
        if ([] === $pairs) {
            return [];
        }

        $wanted = [];
        foreach ($pairs as [$from, $to]) {
            $wanted["{$from}\0{$to}"] = true;
        }
        $froms = array_column($pairs, 0) |> array_unique(...) |> array_values(...);
        $tos = array_column($pairs, 1) |> array_unique(...) |> array_values(...);

        // The IN filters select too much (every from x every to), so keep only
        // the exact pairs asked for.
        $edges = [];
        foreach ($this->db->fetchAllAssociative(
            $this->sql($this->edgeSelect(true) . ' WHERE f.qualifiedId IN (?) AND t.qualifiedId IN (?)'),
            [$froms, $tos],
            [ArrayParameterType::STRING, ArrayParameterType::STRING],
        ) as $row) {
            $key = Support\Value::string($row['from_id']) . "\0" . Support\Value::string($row['to_id']);
            if (isset($wanted[$key])) {
                $edges[$key] = $this->decode($row['props']);
            }
        }

        return $edges;
    }

    private function version(): int
    {
        return Support\Value::int($this->db->fetchOne($this->sql('SELECT version FROM ' . $this->metaTable . ' WHERE id = 1')));
    }

    /**
     * Gives every change to nodes or edges a new version, which retires every
     * cached graph.
     */
    private function bumpVersion(): void
    {
        $this->db->executeStatement($this->sql('UPDATE ' . $this->metaTable . ' SET version = version + 1 WHERE id = 1'));
    }

    /**
     * Runs writes in one transaction.
     *
     * Rows are upserted with a select followed by an insert or an update,
     * because there is no portable UPSERT. So two writers can race to insert
     * the same key. The writer that loses the race gets a unique violation, and
     * retries, this time finding the row.
     *
     * @param \Closure(): void $work
     */
    private function write(\Closure $work): void
    {
        for ($attempt = 1;; $attempt++) {
            try {
                $this->db->transactional($work);

                return;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 2) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Returns $sql with the camelCase column names quoted
     * (quoteSingleIdentifier()), so the names keep the camelCase.
     *
     * PostgreSQL folds an unquoted name to lower case. Every statement goes
     * through sql().
     */
    private function sql(string $sql): string
    {
        return $this->statements[$sql] ??= preg_replace_callback('/\\b(?:' . implode('|', self::COLUMNS) . ')\\b/', fn (array $m): string => $this->quote($m[0]), $sql);
    }

    /**
     * Returns the column => value map of a row, with the column names quoted
     * the same way as sql(), for insert(), update() and delete().
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function columns(array $row): array
    {
        $quoted = [];
        foreach ($row as $column => $value) {
            $quoted[in_array($column, self::COLUMNS, true) ? $this->quote($column) : $column] = $value;
        }

        return $quoted;
    }

    private function quote(string $column): string
    {
        return $this->quoted[$column] ??= $this->db->getDatabasePlatform()->quoteSingleIdentifier($column);
    }

    /**
     * Inserts the row, or merges $props into the existing properties of the
     * row.
     *
     * @param array<string,int|string> $key
     *   primary key column => value
     * @param array<string,mixed> $props
     */
    private function mergeRow(string $table, array $key, array $props): void
    {
        $where = implode(' AND ', array_map(static fn (string $column): string => "{$column} = ?", array_keys($key)));
        $existing = $this->db->fetchOne($this->sql("SELECT props FROM {$table} WHERE {$where}"), array_values($key));

        if (false === $existing) {
            $this->db->insert($table, $this->columns([...$key, 'props' => $this->encode($props)]));
        } else {
            $this->db->update($table, $this->columns(['props' => $this->encode(array_replace($this->decode($existing), $props))]), $this->columns($key));
        }
    }

    /**
     * @param list<array{0: int|string, 1: array<string,mixed>}> $chunk
     *   [qualified id, props]
     */
    private function importNodes(array $chunk): void
    {
        $merged = [];
        foreach ($chunk as [$id, $props]) {
            $merged[(string) $id] = array_replace($merged[(string) $id] ?? [], $props);
        }
        $ids = array_map('strval', array_keys($merged));

        $existing = [];
        foreach ($this->db->fetchAllAssociative($this->sql('SELECT nodeKey, qualifiedId, props FROM ' . $this->nodeTable . ' WHERE qualifiedId IN (?)'), [$ids], [ArrayParameterType::STRING]) as $row) {
            $existing[Support\Value::string($row['qualifiedId'])] = [Support\Value::int($row['nodeKey']), $this->decode($row['props'])];
        }

        // New rows go in as one multi-row INSERT. Existing rows are updated in
        // place, because edges reference the existing nodes' keys, and deleting
        // and reinserting would violate the foreign keys.
        $new = [];
        foreach ($ids as $id) {
            $props = $merged[$id];
            if (isset($existing[$id])) {
                $this->db->update($this->nodeTable, $this->columns(['props' => $this->encode(array_replace($existing[$id][1], $props))]), $this->columns(['nodeKey' => $existing[$id][0]]));
            } else {
                $new[] = [$id, $this->encode($props)];
            }
        }
        $this->insertMany($this->nodeTable, ['qualifiedId', 'props'], $new);
    }

    /**
     * @param list<array{0: mixed, 1: EdgeRow}> $chunk
     *   [index, [from, to, props]]
     */
    private function importEdges(array $chunk): void
    {
        // Keyed by the keys of the two edge nodes.
        $ids = [];
        foreach ($chunk as [, [$from, $to]]) {
            $ids[$from] = $ids[$to] = true;
        }
        $keys = $this->keys(array_map('strval', array_keys($ids)));
        if (count($keys) !== count($ids)) {
            throw new \InvalidArgumentException('Unknown node in edges');
        }
        $merged = [];
        foreach ($chunk as [, [$from, $to, $props]]) {
            [$from, $to] = [$keys[$from], $keys[$to]];
            $merged["{$from}:{$to}"] = [$from, $to, array_replace($merged["{$from}:{$to}"][2] ?? [], $props)];
        }

        // The IN filters select too much (every from x every to), so keep only
        // the exact pairs in this chunk.
        foreach ($this->db->fetchAllAssociative(
            $this->sql('SELECT fromKey, toKey, props FROM ' . $this->edgeTable . ' WHERE fromKey IN (?) AND toKey IN (?)'),
            [array_column($merged, 0) |> array_unique(...) |> array_values(...), array_column($merged, 1) |> array_unique(...) |> array_values(...)],
            [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER],
        ) as $row) {
            [$from, $to] = [Support\Value::int($row['fromKey']), Support\Value::int($row['toKey'])];
            $key = "{$from}:{$to}";
            if (isset($merged[$key])) {
                $this->db->update(
                    $this->edgeTable,
                    $this->columns(['props' => $this->encode(array_replace($this->decode($row['props']), $merged[$key][2]))]),
                    $this->columns(['fromKey' => $from, 'toKey' => $to]),
                );
                unset($merged[$key]);
            }
        }

        $this->insertMany($this->edgeTable, ['fromKey', 'toKey', 'props'], array_map(
            fn (array $e): array => [$e[0], $e[1], $this->encode($e[2])],
            array_values($merged),
        ));
    }

    /**
     * Inserts the rows with one multi-row INSERT, the portable way to load
     * quickly.
     *
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    private function insertMany(string $table, array $columns, array $rows): void
    {
        if ([] === $rows) {
            return;
        }

        $tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        // Only the start goes through sql(), which remembers each statement:
        // the tuples vary in number.
        $this->db->executeStatement(
            $this->sql("INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES ') . implode(', ', array_fill(0, count($rows), $tuple)),
            array_merge(...$rows),
        );
    }

    /**
     * @template K
     * @template V
     *
     * @param iterable<K, V> $rows
     *
     * @return \Generator<list<array{0: K, 1: V}>>
     *   chunks of [key, value]
     */
    private static function chunked(iterable $rows, int $size): \Generator
    {
        $chunk = [];
        foreach ($rows as $key => $row) {
            $chunk[] = [$key, $row];
            if (count($chunk) === $size) {
                yield $chunk;
                $chunk = [];
            }
        }
        if ([] !== $chunk) {
            yield $chunk;
        }
    }

    /**
     * @param array<string,mixed> $props
     */
    private function encode(array $props): string
    {
        // Cast to object, so an empty map is encoded as {}, not [].
        return json_encode((object) $props, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string,mixed>
     */
    private function decode(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true, 512, \JSON_THROW_ON_ERROR) : $json;

        return is_array($data) ? $data : [];
    }
}
