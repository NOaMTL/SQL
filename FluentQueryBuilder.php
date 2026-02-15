<?php

declare(strict_types=1);

/**
 * Mini Query Builder orienté objet (style Eloquent / Doctrine).
 * Autheur : Yohan Chabaud
 *
 * Fonctionnalités:
 * - where / orWhere
 * - whereIn / orWhereIn
 * - whereNotIn / whereNull / whereNotNull / whereBetween
 * - andX / orX (groupes de conditions)
 * - join / leftJoin / rightJoin
 * - groupBy / having
 * - distinct
 * - whereNotBetween / orWhereNotBetween
 * - when (chaînage conditionnel)
 * - sécurité: allowlists tables/colonnes + opérateurs validés
 * - agrégations: sum / avg / min / max / countDistinct
 * - whereLike / orWhereLike
 * - whereExists / whereNotExists
 * - whereColumn / orWhereColumn
 * - fromSub / joinSub
 * - toArray (debug sql + bindings)
 * - CRUD: insert / insertGetId / update / delete / upsert
 * - transaction helper
 * - dialectes SQL: mysql / pgsql / sqlite / sqlsrv (+ version SQL Server)
 * - orderBy
 * - limit / offset
 * - exécution via PDO (get / first / exists / count)
 * - chaînage fluent
 */
final class FluentQueryBuilder
{
    /** @var array<int, string> */
    private const ALLOWED_COMPARISON_OPERATORS = [
        '=', '!=', '<>', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'IS', 'IS NOT',
        'BETWEEN', 'NOT BETWEEN', 'IN', 'NOT IN',
    ];

    /** @var array<int, string> */
    private const ALLOWED_JOIN_OPERATORS = ['=', '!=', '<>', '>', '>=', '<', '<='];

    /** @var array<int, string> */
    private const ALLOWED_COLUMN_OPERATORS = ['=', '!=', '<>', '>', '>=', '<', '<='];

    /** @var array<int, string> */
    private const ALLOWED_DIALECTS = ['mysql', 'pgsql', 'sqlite', 'sqlsrv'];

    private string $table = '';

    /** @var array<int, string> */
    private array $columns = ['*'];

    /**
     * @var array<int, array{boolean: 'AND'|'OR', sql: string, bindings: array<int, mixed>}>
     */
    private array $wheres = [];

    /**
     * @var array<int, array{type: 'INNER'|'LEFT'|'RIGHT', table: string, first: string, operator: string, second: string, bindings: array<int, mixed>}>
     */
    private array $joins = [];

    /** @var array<int, string> */
    private array $groups = [];

    /**
     * @var array<int, array{boolean: 'AND'|'OR', sql: string, bindings: array<int, mixed>}>
     */
    private array $havings = [];

    /** @var array<int, array{column: string, direction: 'ASC'|'DESC'}> */
    private array $orders = [];

    private ?int $limitValue = null;
    private ?int $offsetValue = null;

    private ?PDO $connection = null;

    private int $fetchMode = PDO::FETCH_ASSOC;

    private bool $isDistinct = false;

    private string $dialect = 'mysql';

    private int $sqlServerVersion = 2012;

    /** @var array<int, mixed> */
    private array $fromBindings = [];

    /** @var array<int, string> */
    private array $allowedTables = [];

    /** @var array<int, string> */
    private array $allowedColumns = [];

    public static function query(): self
    {
        return new self();
    }

    public static function using(PDO $connection): self
    {
        return (new self())->setConnection($connection);
    }

    public function newQuery(): self
    {
        $builder = new self();
        $builder->connection = $this->connection;
        $builder->fetchMode = $this->fetchMode;
        $builder->dialect = $this->dialect;
        $builder->allowedTables = $this->allowedTables;
        $builder->allowedColumns = $this->allowedColumns;

        return $builder;
    }

    public function reset(): self
    {
        $this->table = '';
        $this->fromBindings = [];
        $this->columns = ['*'];
        $this->wheres = [];
        $this->joins = [];
        $this->groups = [];
        $this->havings = [];
        $this->orders = [];
        $this->limitValue = null;
        $this->offsetValue = null;
        $this->isDistinct = false;

        return $this;
    }

    public function setConnection(PDO $connection): self
    {
        $this->connection = $connection;

        return $this;
    }

    public function fetchMode(int $fetchMode): self
    {
        $this->fetchMode = $fetchMode;

        return $this;
    }

    public function setDialect(string $dialect): self
    {
        $normalized = strtolower(trim($dialect));
        if (!in_array($normalized, self::ALLOWED_DIALECTS, true)) {
            throw new InvalidArgumentException('Unsupported SQL dialect.');
        }

        $this->dialect = $normalized;

        return $this;
    }

    public function setSqlServerVersion(int $version): self
    {
        if ($version < 2000) {
            throw new InvalidArgumentException('SQL Server version must be >= 2000.');
        }

        $this->sqlServerVersion = $version;

        return $this;
    }

    public function allowTables(string ...$tables): self
    {
        $this->allowedTables = array_values(array_unique(array_map(
            static fn (string $table): string => strtolower(trim($table)),
            $tables
        )));

        return $this;
    }

    public function allowColumns(string ...$columns): self
    {
        $this->allowedColumns = array_values(array_unique(array_map(
            static fn (string $column): string => strtolower(trim($column)),
            $columns
        )));

        return $this;
    }

    public function table(string $table): self
    {
        $trimmedTable = trim($table);
        $this->assertTableAllowed($trimmedTable);

        $this->table = $trimmedTable;

        return $this;
    }

    public function from(string $table): self
    {
        return $this->table($table);
    }

    public function fromSub(self|callable|string $subquery, string $alias): self
    {
        [$sql, $bindings] = $this->resolveSubquery($subquery);

        $this->table = '(' . $sql . ') ' . trim($alias);
        $this->fromBindings = $bindings;

        return $this;
    }

    public function select(string ...$columns): self
    {
        if ($columns === []) {
            $this->columns = ['*'];

            return $this;
        }

        foreach ($columns as $column) {
            $this->assertColumnAllowed($column);
        }

        $this->columns = array_map(static fn (string $column): string => trim($column), $columns);

        return $this;
    }

    public function distinct(bool $distinct = true): self
    {
        $this->isDistinct = $distinct;

        return $this;
    }

    public function where(string|callable $column, mixed $operator = null, mixed $value = null): self
    {
        return $this->addWhere('AND', $column, $operator, $value);
    }

    public function orWhere(string|callable $column, mixed $operator = null, mixed $value = null): self
    {
        return $this->addWhere('OR', $column, $operator, $value);
    }

    public function whereIn(string $column, array $values): self
    {
        return $this->addWhereIn('AND', $column, $values);
    }

    public function orWhereIn(string $column, array $values): self
    {
        return $this->addWhereIn('OR', $column, $values);
    }

    public function whereNotIn(string $column, array $values): self
    {
        return $this->addWhereNotIn('AND', $column, $values);
    }

    public function orWhereNotIn(string $column, array $values): self
    {
        return $this->addWhereNotIn('OR', $column, $values);
    }

    public function whereNull(string $column): self
    {
        return $this->pushWhere('AND', trim($column) . ' IS NULL');
    }

    public function orWhereNull(string $column): self
    {
        return $this->pushWhere('OR', trim($column) . ' IS NULL');
    }

    public function whereNotNull(string $column): self
    {
        return $this->pushWhere('AND', trim($column) . ' IS NOT NULL');
    }

    public function orWhereNotNull(string $column): self
    {
        return $this->pushWhere('OR', trim($column) . ' IS NOT NULL');
    }

    public function whereBetween(string $column, array $values): self
    {
        return $this->addWhereBetween('AND', $column, $values);
    }

    public function orWhereBetween(string $column, array $values): self
    {
        return $this->addWhereBetween('OR', $column, $values);
    }

    public function whereNotBetween(string $column, array $values): self
    {
        return $this->addWhereNotBetween('AND', $column, $values);
    }

    public function orWhereNotBetween(string $column, array $values): self
    {
        return $this->addWhereNotBetween('OR', $column, $values);
    }

    public function whereLike(string $column, string $pattern): self
    {
        return $this->where($column, 'LIKE', $pattern);
    }

    public function orWhereLike(string $column, string $pattern): self
    {
        return $this->orWhere($column, 'LIKE', $pattern);
    }

    public function whereExists(self|callable|string $subquery): self
    {
        return $this->addWhereExists('AND', $subquery, false);
    }

    public function whereColumn(string $first, mixed $operator = null, mixed $second = null): self
    {
        return $this->addWhereColumn('AND', $first, $operator, $second);
    }

    public function orWhereColumn(string $first, mixed $operator = null, mixed $second = null): self
    {
        return $this->addWhereColumn('OR', $first, $operator, $second);
    }

    public function orWhereExists(self|callable|string $subquery): self
    {
        return $this->addWhereExists('OR', $subquery, false);
    }

    public function whereNotExists(self|callable|string $subquery): self
    {
        return $this->addWhereExists('AND', $subquery, true);
    }

    public function orWhereNotExists(self|callable|string $subquery): self
    {
        return $this->addWhereExists('OR', $subquery, true);
    }

    public function when(bool $condition, callable $then, ?callable $else = null): self
    {
        if ($condition) {
            $then($this);

            return $this;
        }

        if ($else !== null) {
            $else($this);
        }

        return $this;
    }

    public function andX(callable $callback): self
    {
        return $this->addGroup('AND', $callback);
    }

    public function orX(callable $callback): self
    {
        return $this->addGroup('OR', $callback);
    }

    public function join(string $table, string $first, string $operator, string $second): self
    {
        return $this->addJoin('INNER', $table, $first, $operator, $second);
    }

    public function leftJoin(string $table, string $first, string $operator, string $second): self
    {
        return $this->addJoin('LEFT', $table, $first, $operator, $second);
    }

    public function rightJoin(string $table, string $first, string $operator, string $second): self
    {
        return $this->addJoin('RIGHT', $table, $first, $operator, $second);
    }

    public function joinSub(self|callable|string $subquery, string $alias, string $first, string $operator, string $second): self
    {
        [$sql, $bindings] = $this->resolveSubquery($subquery);

        return $this->addJoin('INNER', '(' . $sql . ') ' . trim($alias), $first, $operator, $second, $bindings);
    }

    public function leftJoinSub(self|callable|string $subquery, string $alias, string $first, string $operator, string $second): self
    {
        [$sql, $bindings] = $this->resolveSubquery($subquery);

        return $this->addJoin('LEFT', '(' . $sql . ') ' . trim($alias), $first, $operator, $second, $bindings);
    }

    public function rightJoinSub(self|callable|string $subquery, string $alias, string $first, string $operator, string $second): self
    {
        [$sql, $bindings] = $this->resolveSubquery($subquery);

        return $this->addJoin('RIGHT', '(' . $sql . ') ' . trim($alias), $first, $operator, $second, $bindings);
    }

    public function groupBy(string ...$columns): self
    {
        if ($columns === []) {
            return $this;
        }

        foreach ($columns as $column) {
            $trimmed = trim($column);
            if ($trimmed !== '') {
                $this->assertColumnAllowed($trimmed);
                $this->groups[] = $trimmed;
            }
        }

        return $this;
    }

    public function having(string|callable $column, mixed $operator = null, mixed $value = null): self
    {
        return $this->addHaving('AND', $column, $operator, $value);
    }

    public function orHaving(string|callable $column, mixed $operator = null, mixed $value = null): self
    {
        return $this->addHaving('OR', $column, $operator, $value);
    }

    public function havingIn(string $column, array $values): self
    {
        return $this->addHavingIn('AND', $column, $values);
    }

    public function orHavingIn(string $column, array $values): self
    {
        return $this->addHavingIn('OR', $column, $values);
    }

    public function andHavingX(callable $callback): self
    {
        return $this->addHavingGroup('AND', $callback);
    }

    public function orHavingX(callable $callback): self
    {
        return $this->addHavingGroup('OR', $callback);
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $direction = strtoupper(trim($direction));
        if (!in_array($direction, ['ASC', 'DESC'], true)) {
            throw new InvalidArgumentException('orderBy direction must be ASC or DESC.');
        }

        $this->assertColumnAllowed($column);

        $this->orders[] = [
            'column' => trim($column),
            'direction' => $direction,
        ];

        return $this;
    }

    public function limit(int $limit): self
    {
        if ($limit < 0) {
            throw new InvalidArgumentException('limit must be >= 0.');
        }

        $this->limitValue = $limit;

        return $this;
    }

    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new InvalidArgumentException('offset must be >= 0.');
        }

        $this->offsetValue = $offset;

        return $this;
    }

    public function toSql(): string
    {
        if ($this->table === '') {
            throw new LogicException('No table selected. Use table() or from().');
        }

        if ($this->dialect === 'sqlsrv' && $this->sqlServerVersion < 2012 && $this->offsetValue !== null) {
            return $this->buildLegacySqlServerOffsetSql();
        }

        $selectPrefix = $this->buildSelectPrefix();
        $sql = $selectPrefix . implode(', ', $this->columns) . ' ' . $this->buildFromAndFiltersSql();

        if ($this->orders !== []) {
            $sql .= ' ORDER BY ' . $this->buildOrderList();
        }

        $sql .= $this->compileLimitOffset();

        return $sql;
    }

    /** @return array<int, mixed> */
    public function getBindings(): array
    {
        $bindings = $this->fromBindings;

        foreach ($this->joins as $join) {
            foreach ($join['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        foreach ($this->wheres as $where) {
            foreach ($where['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        foreach ($this->havings as $having) {
            foreach ($having['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        return $bindings;
    }

    public function toRawSql(): string
    {
        $sql = $this->toSql();
        $bindings = $this->getBindings();

        foreach ($bindings as $value) {
            $replacement = $this->quoteForDebug($value);
            $sql = preg_replace('/\?/', $replacement, $sql, 1) ?? $sql;
        }

        return $sql;
    }

    /**
     * @return array{sql: string, raw_sql: string, bindings: array<int, mixed>}
     */
    public function toArray(): array
    {
        return [
            'sql' => $this->toSql(),
            'raw_sql' => $this->toRawSql(),
            'bindings' => $this->getBindings(),
        ];
    }

    /** @return array<int, mixed> */
    public function get(): array
    {
        $statement = $this->execute();
        $rows = $statement->fetchAll($this->fetchMode);

        return is_array($rows) ? $rows : [];
    }

    public function first(): mixed
    {
        $clone = clone $this;
        $statement = $clone->limit(1)->execute();

        return $statement->fetch($this->fetchMode);
    }

    public function exists(): bool
    {
        $clone = clone $this;
        $clone->select('1')->limit(1);

        return $clone->first() !== false;
    }

    public function count(string $column = '*'): int
    {
        return (int) ($this->aggregate('COUNT', $column) ?? 0);
    }

    public function countDistinct(string $column): int
    {
        return (int) $this->aggregate('COUNT', 'DISTINCT ' . $column);
    }

    public function sum(string $column): float
    {
        return (float) $this->aggregate('SUM', $column);
    }

    public function avg(string $column): float
    {
        return (float) $this->aggregate('AVG', $column);
    }

    public function min(string $column): mixed
    {
        return $this->aggregate('MIN', $column);
    }

    public function max(string $column): mixed
    {
        return $this->aggregate('MAX', $column);
    }

    public function execute(): PDOStatement
    {
        if ($this->connection === null) {
            throw new LogicException('No PDO connection defined. Use setConnection() or using().');
        }

        $statement = $this->connection->prepare($this->toSql());
        if ($statement === false) {
            throw new RuntimeException('Failed to prepare SQL statement.');
        }

        $statement->execute($this->getBindings());

        return $statement;
    }

    public function insert(array $data): int
    {
        if ($this->table === '') {
            throw new LogicException('No table selected. Use table() or from().');
        }

        if ($data === []) {
            throw new InvalidArgumentException('insert() expects a non-empty data array.');
        }

        foreach (array_keys($data) as $column) {
            $this->assertColumnAllowed((string) $column);
        }

        $columns = array_keys($data);
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $sql = 'INSERT INTO ' . $this->table . ' (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')';

        return $this->runAffectingStatement($sql, array_values($data));
    }

    public function insertGetId(array $data): string|int
    {
        $this->insert($data);

        if ($this->connection === null) {
            throw new LogicException('No PDO connection defined. Use setConnection() or using().');
        }

        return $this->connection->lastInsertId();
    }

    public function update(array $data): int
    {
        if ($this->table === '') {
            throw new LogicException('No table selected. Use table() or from().');
        }

        if ($data === []) {
            throw new InvalidArgumentException('update() expects a non-empty data array.');
        }

        foreach (array_keys($data) as $column) {
            $this->assertColumnAllowed((string) $column);
        }

        $setParts = [];
        foreach (array_keys($data) as $column) {
            $setParts[] = $column . ' = ?';
        }

        $sql = 'UPDATE ' . $this->table . ' SET ' . implode(', ', $setParts);
        if ($this->wheres !== []) {
            $sql .= ' WHERE ' . $this->buildBooleanClause($this->wheres);
        }

        return $this->runAffectingStatement($sql, [...array_values($data), ...$this->getBindingsForWhereOnly()]);
    }

    public function delete(): int
    {
        if ($this->table === '') {
            throw new LogicException('No table selected. Use table() or from().');
        }

        $sql = 'DELETE FROM ' . $this->table;
        if ($this->wheres !== []) {
            $sql .= ' WHERE ' . $this->buildBooleanClause($this->wheres);
        }

        return $this->runAffectingStatement($sql, $this->getBindingsForWhereOnly());
    }

    public function upsert(array $data, array|string $uniqueBy, array $updateColumns = []): int
    {
        if ($this->table === '') {
            throw new LogicException('No table selected. Use table() or from().');
        }

        if ($data === []) {
            throw new InvalidArgumentException('upsert() expects a non-empty data array.');
        }

        $uniqueColumns = is_array($uniqueBy) ? $uniqueBy : [$uniqueBy];
        if ($uniqueColumns === []) {
            throw new InvalidArgumentException('upsert() expects at least one unique column.');
        }

        foreach ($uniqueColumns as $column) {
            $this->assertColumnAllowed((string) $column);
        }

        foreach (array_keys($data) as $column) {
            $this->assertColumnAllowed((string) $column);
        }

        $allColumns = array_keys($data);
        $columns = implode(', ', $allColumns);
        $placeholders = implode(', ', array_fill(0, count($allColumns), '?'));

        if ($updateColumns === []) {
            $updateColumns = array_values(array_filter(
                $allColumns,
                static fn (string $column): bool => !in_array($column, $uniqueColumns, true)
            ));
        }

        foreach ($updateColumns as $column) {
            $this->assertColumnAllowed((string) $column);
        }

        $sql = 'INSERT INTO ' . $this->table . ' (' . $columns . ') VALUES (' . $placeholders . ')';

        if ($this->dialect === 'mysql') {
            if ($updateColumns !== []) {
                $updates = array_map(static fn (string $column): string => $column . ' = VALUES(' . $column . ')', $updateColumns);
                $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);
            }
        } elseif (in_array($this->dialect, ['pgsql', 'sqlite'], true)) {
            $sql .= ' ON CONFLICT (' . implode(', ', $uniqueColumns) . ')';

            if ($updateColumns === []) {
                $sql .= ' DO NOTHING';
            } else {
                $updates = array_map(static fn (string $column): string => $column . ' = excluded.' . $column, $updateColumns);
                $sql .= ' DO UPDATE SET ' . implode(', ', $updates);
            }
        } else {
            throw new LogicException('upsert() is not implemented for sqlsrv in this lightweight builder.');
        }

        return $this->runAffectingStatement($sql, array_values($data));
    }

    public function transaction(callable $callback): mixed
    {
        if ($this->connection === null) {
            throw new LogicException('No PDO connection defined. Use setConnection() or using().');
        }

        $startedHere = !$this->connection->inTransaction();
        if ($startedHere) {
            $this->connection->beginTransaction();
        }

        try {
            $result = $callback($this, $this->connection);

            if ($startedHere) {
                $this->connection->commit();
            }

            return $result;
        } catch (Throwable $throwable) {
            if ($startedHere && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            throw $throwable;
        }
    }

    public static function transactionWith(PDO $connection, callable $callback): mixed
    {
        return self::using($connection)->transaction($callback);
    }

    /**
     * @return array{data: array<int, mixed>, total: int, per_page: int, current_page: int, last_page: int}
     */
    public function paginate(int $page = 1, int $perPage = 15): array
    {
        if ($page < 1) {
            throw new InvalidArgumentException('page must be >= 1.');
        }

        if ($perPage < 1) {
            throw new InvalidArgumentException('perPage must be >= 1.');
        }

        $total = $this->count();
        $offset = ($page - 1) * $perPage;

        $rowsQuery = clone $this;
        $rows = $rowsQuery->limit($perPage)->offset($offset)->get();

        $lastPage = $total > 0 ? (int) ceil($total / $perPage) : 1;

        return [
            'data' => $rows,
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => $lastPage,
        ];
    }

    private function addWhere(string $boolean, string|callable $column, mixed $operator, mixed $value): self
    {
        if (is_callable($column)) {
            return $this->addGroup($boolean, $column);
        }

        $this->assertColumnAllowed($column);

        [$normalizedOperator, $normalizedValue] = $this->normalizeOperatorAndValue($operator, $value);
        $this->assertOperatorAllowed($normalizedOperator);

        if ($normalizedValue === null) {
            if (in_array($normalizedOperator, ['=', 'IS'], true)) {
                return $this->pushWhere($boolean, $column . ' IS NULL');
            }

            if (in_array($normalizedOperator, ['!=', '<>', 'IS NOT'], true)) {
                return $this->pushWhere($boolean, $column . ' IS NOT NULL');
            }
        }

        return $this->pushWhere($boolean, $column . ' ' . $normalizedOperator . ' ?', [$normalizedValue]);
    }

    private function addWhereIn(string $boolean, string $column, array $values): self
    {
        $this->assertColumnAllowed($column);

        if ($values === []) {
            // whereIn([]) doit retourner aucun résultat
            return $this->pushWhere($boolean, '1 = 0');
        }

        $placeholders = implode(', ', array_fill(0, count($values), '?'));

        return $this->pushWhere($boolean, $column . ' IN (' . $placeholders . ')', array_values($values));
    }

    private function addWhereNotIn(string $boolean, string $column, array $values): self
    {
        $this->assertColumnAllowed($column);

        if ($values === []) {
            // whereNotIn([]) ne doit rien filtrer
            return $this;
        }

        $placeholders = implode(', ', array_fill(0, count($values), '?'));

        return $this->pushWhere($boolean, $column . ' NOT IN (' . $placeholders . ')', array_values($values));
    }

    private function addWhereBetween(string $boolean, string $column, array $values): self
    {
        $this->assertColumnAllowed($column);

        if (count($values) !== 2) {
            throw new InvalidArgumentException('whereBetween expects exactly 2 values.');
        }

        $bounds = array_values($values);

        return $this->pushWhere($boolean, $column . ' BETWEEN ? AND ?', [$bounds[0], $bounds[1]]);
    }

    private function addWhereNotBetween(string $boolean, string $column, array $values): self
    {
        $this->assertColumnAllowed($column);

        if (count($values) !== 2) {
            throw new InvalidArgumentException('whereNotBetween expects exactly 2 values.');
        }

        $bounds = array_values($values);

        return $this->pushWhere($boolean, $column . ' NOT BETWEEN ? AND ?', [$bounds[0], $bounds[1]]);
    }

    private function addWhereExists(string $boolean, self|callable|string $subquery, bool $not): self
    {
        [$sql, $bindings] = $this->resolveSubquery($subquery);
        $prefix = $not ? 'NOT EXISTS' : 'EXISTS';

        return $this->pushWhere($boolean, $prefix . ' (' . $sql . ')', $bindings);
    }

    private function addWhereColumn(string $boolean, string $first, mixed $operator, mixed $second): self
    {
        $this->assertColumnAllowed($first);

        if ($second === null && is_string($operator)) {
            $this->assertColumnAllowed($operator);

            return $this->pushWhere($boolean, trim($first) . ' = ' . trim($operator));
        }

        if (!is_string($operator) || !is_string($second)) {
            throw new InvalidArgumentException('whereColumn expects (first, second) or (first, operator, second).');
        }

        $this->assertColumnAllowed($second);

        $normalizedOperator = strtoupper(trim($operator));
        if (!in_array($normalizedOperator, self::ALLOWED_COLUMN_OPERATORS, true)) {
            throw new InvalidArgumentException('Column comparison operator is not allowed.');
        }

        return $this->pushWhere($boolean, trim($first) . ' ' . $normalizedOperator . ' ' . trim($second));
    }

    private function addHaving(string $boolean, string|callable $column, mixed $operator, mixed $value): self
    {
        if (is_callable($column)) {
            return $this->addHavingGroup($boolean, $column);
        }

        $this->assertColumnAllowed($column);

        [$normalizedOperator, $normalizedValue] = $this->normalizeOperatorAndValue($operator, $value);
        $this->assertOperatorAllowed($normalizedOperator);

        if ($normalizedValue === null) {
            if (in_array($normalizedOperator, ['=', 'IS'], true)) {
                return $this->pushHaving($boolean, $column . ' IS NULL');
            }

            if (in_array($normalizedOperator, ['!=', '<>', 'IS NOT'], true)) {
                return $this->pushHaving($boolean, $column . ' IS NOT NULL');
            }
        }

        return $this->pushHaving($boolean, $column . ' ' . $normalizedOperator . ' ?', [$normalizedValue]);
    }

    private function addHavingIn(string $boolean, string $column, array $values): self
    {
        $this->assertColumnAllowed($column);

        if ($values === []) {
            return $this->pushHaving($boolean, '1 = 0');
        }

        $placeholders = implode(', ', array_fill(0, count($values), '?'));

        return $this->pushHaving($boolean, $column . ' IN (' . $placeholders . ')', array_values($values));
    }

    private function addJoin(string $type, string $table, string $first, string $operator, string $second, array $bindings = []): self
    {
        if (str_starts_with(trim($table), '(') === false) {
            $this->assertTableAllowed($table);
        }
        $this->assertColumnAllowed($first);
        $this->assertColumnAllowed($second);

        $normalizedOperator = strtoupper(trim($operator));
        if (!in_array($normalizedOperator, self::ALLOWED_JOIN_OPERATORS, true)) {
            throw new InvalidArgumentException('Join operator is not allowed.');
        }

        $this->joins[] = [
            'type' => $type,
            'table' => trim($table),
            'first' => trim($first),
            'operator' => $normalizedOperator,
            'second' => trim($second),
            'bindings' => array_values($bindings),
        ];

        return $this;
    }

    private function addGroup(string $boolean, callable $callback): self
    {
        $group = new self();
        $callback($group);

        if ($group->wheres === []) {
            return $this;
        }

        return $this->pushWhere($boolean, '(' . $this->buildBooleanClause($group->wheres) . ')', $group->getBindings());
    }

    private function addHavingGroup(string $boolean, callable $callback): self
    {
        $group = new self();
        $callback($group);

        if ($group->havings === []) {
            return $this;
        }

        return $this->pushHaving($boolean, '(' . $this->buildBooleanClause($group->havings) . ')', $group->getHavingBindings());
    }

    private function pushWhere(string $boolean, string $sql, array $bindings = []): self
    {
        $this->wheres[] = [
            'boolean' => $boolean,
            'sql' => $sql,
            'bindings' => $bindings,
        ];

        return $this;
    }

    private function pushHaving(string $boolean, string $sql, array $bindings = []): self
    {
        $this->havings[] = [
            'boolean' => $boolean,
            'sql' => $sql,
            'bindings' => $bindings,
        ];

        return $this;
    }

    /**
     * @param array<int, array{boolean: 'AND'|'OR', sql: string, bindings: array<int, mixed>}> $clauses
     */
    private function buildBooleanClause(array $clauses): string
    {
        $parts = [];

        foreach ($clauses as $index => $clause) {
            $prefix = $index === 0 ? '' : ' ' . $clause['boolean'] . ' ';
            $parts[] = $prefix . $clause['sql'];
        }

        return implode('', $parts);
    }

    private function buildFromAndFiltersSql(): string
    {
        $sql = 'FROM ' . $this->table;

        if ($this->joins !== []) {
            $joinParts = array_map(
                static fn (array $join): string => $join['type'] . ' JOIN ' . $join['table'] . ' ON ' . $join['first'] . ' ' . $join['operator'] . ' ' . $join['second'],
                $this->joins
            );

            $sql .= ' ' . implode(' ', $joinParts);
        }

        if ($this->wheres !== []) {
            $sql .= ' WHERE ' . $this->buildBooleanClause($this->wheres);
        }

        if ($this->groups !== []) {
            $sql .= ' GROUP BY ' . implode(', ', $this->groups);
        }

        if ($this->havings !== []) {
            $sql .= ' HAVING ' . $this->buildBooleanClause($this->havings);
        }

        return $sql;
    }

    private function buildOrderList(): string
    {
        $orderParts = array_map(
            static fn (array $order): string => $order['column'] . ' ' . $order['direction'],
            $this->orders
        );

        return implode(', ', $orderParts);
    }

    private function buildLegacySqlServerOffsetSql(): string
    {
        $orderBy = $this->orders !== [] ? $this->buildOrderList() : '(SELECT NULL)';

        $innerSelectPrefix = 'SELECT ';
        if ($this->isDistinct) {
            $innerSelectPrefix .= 'DISTINCT ';
        }

        $innerSql = $innerSelectPrefix
            . implode(', ', $this->columns)
            . ', ROW_NUMBER() OVER (ORDER BY ' . $orderBy . ') AS __fqb_rownum '
            . $this->buildFromAndFiltersSql();

        $offset = $this->offsetValue ?? 0;
        $sql = 'SELECT * FROM (' . $innerSql . ') AS __fqb_paged WHERE __fqb_rownum > ' . $offset;

        if ($this->limitValue !== null) {
            $sql .= ' AND __fqb_rownum <= ' . ($offset + $this->limitValue);
        }

        $sql .= ' ORDER BY __fqb_rownum';

        return $sql;
    }

    private function compileLimitOffset(): string
    {
        if ($this->limitValue === null && $this->offsetValue === null) {
            return '';
        }

        if ($this->dialect === 'sqlsrv') {
            if ($this->sqlServerVersion < 2012) {
                // LIMIT est géré via TOP dans buildSelectPrefix()
                return '';
            }

            $sql = '';
            if ($this->orders === []) {
                $sql .= ' ORDER BY (SELECT 0)';
            }

            $offset = $this->offsetValue ?? 0;
            $sql .= ' OFFSET ' . $offset . ' ROWS';

            if ($this->limitValue !== null) {
                $sql .= ' FETCH NEXT ' . $this->limitValue . ' ROWS ONLY';
            }

            return $sql;
        }

        $sql = '';
        if ($this->limitValue !== null) {
            $sql .= ' LIMIT ' . $this->limitValue;
        }

        if ($this->offsetValue !== null) {
            $sql .= ' OFFSET ' . $this->offsetValue;
        }

        return $sql;
    }

    private function buildSelectPrefix(): string
    {
        $prefix = 'SELECT ';

        if ($this->isDistinct) {
            $prefix .= 'DISTINCT ';
        }

        if ($this->dialect === 'sqlsrv' && $this->sqlServerVersion < 2012 && $this->limitValue !== null && $this->offsetValue === null) {
            $prefix .= 'TOP ' . $this->limitValue . ' ';
        }

        return $prefix;
    }

    /** @return array<int, mixed> */
    private function getHavingBindings(): array
    {
        $bindings = [];

        foreach ($this->havings as $having) {
            foreach ($having['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        return $bindings;
    }

    /** @return array{0: string, 1: mixed} */
    private function normalizeOperatorAndValue(mixed $operator, mixed $value): array
    {
        if ($value === null && !is_string($operator)) {
            // where('age', 18) => age = 18
            return ['=', $operator];
        }

        if ($value === null && is_string($operator)) {
            $normalized = strtoupper(trim($operator));

            // where('deleted_at', 'IS', null)
            if (in_array($normalized, self::ALLOWED_COMPARISON_OPERATORS, true)) {
                return [$normalized, null];
            }

            // where('email', 'john@site.tld') => email = 'john@site.tld'
            return ['=', $operator];
        }

        return [strtoupper((string) $operator), $value];
    }

    private function quoteForDebug(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return "'" . str_replace("'", "''", (string) $value) . "'";
    }

    private function assertOperatorAllowed(string $operator): void
    {
        if (!in_array($operator, self::ALLOWED_COMPARISON_OPERATORS, true)) {
            throw new InvalidArgumentException('Operator is not allowed.');
        }
    }

    private function assertTableAllowed(string $table): void
    {
        if ($this->allowedTables === []) {
            return;
        }

        $normalized = strtolower(trim($table));
        if (preg_match('/^([^\s]+)/', $normalized, $matches) === 1) {
            $normalized = $matches[1];
        }

        if (!in_array($normalized, $this->allowedTables, true)) {
            throw new InvalidArgumentException('Table is not allowed by current policy.');
        }
    }

    private function assertColumnAllowed(string $column): void
    {
        if ($this->allowedColumns === []) {
            return;
        }

        if (!in_array(strtolower(trim($column)), $this->allowedColumns, true)) {
            throw new InvalidArgumentException('Column is not allowed by current policy.');
        }
    }

    /** @return array{0: string, 1: array<int, mixed>} */
    private function resolveSubquery(self|callable|string $subquery): array
    {
        if (is_string($subquery)) {
            return [trim($subquery), []];
        }

        if ($subquery instanceof self) {
            return [$subquery->toSql(), $subquery->getBindings()];
        }

        $builder = $this->newQuery();

        $subquery($builder);

        return [$builder->toSql(), $builder->getBindings()];
    }

    /** @return array<int, mixed> */
    private function getBindingsForWhereOnly(): array
    {
        $bindings = [];

        foreach ($this->wheres as $where) {
            foreach ($where['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        return $bindings;
    }

    private function runAffectingStatement(string $sql, array $bindings): int
    {
        if ($this->connection === null) {
            throw new LogicException('No PDO connection defined. Use setConnection() or using().');
        }

        $statement = $this->connection->prepare($sql);
        if ($statement === false) {
            throw new RuntimeException('Failed to prepare SQL statement.');
        }

        $statement->execute(array_values($bindings));

        return $statement->rowCount();
    }

    private function aggregate(string $function, string $column): mixed
    {
        $clone = clone $this;
        $clone->isDistinct = false;
        $clone->orders = [];
        $clone->limitValue = null;
        $clone->offsetValue = null;
        $clone->columns = [$function . '(' . $column . ') AS aggregate_value'];

        $row = $clone->first();

        if (!is_array($row) || !array_key_exists('aggregate_value', $row)) {
            return null;
        }

        return $row['aggregate_value'];
    }
}
