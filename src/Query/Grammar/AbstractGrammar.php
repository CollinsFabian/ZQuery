<?php

declare(strict_types=1);

namespace ZQuery\Query\Grammar;

use ZQuery\Query\QueryBuilder;
use ZQuery\Query\RawExpression;

/**
 * Shared compilation for the built-in grammars. A dialect only supplies its
 * identifier quoting and its UPDATE/DELETE strategy.
 */
abstract class AbstractGrammar implements GrammarInterface
{
    /**
     * Quote a single identifier segment (no dots), doubling embedded quote characters.
     */
    abstract protected function quoteSegment(string $segment): string;

    public function compileSelect(QueryBuilder $builder): array
    {
        $columns = array_map(
            fn($column): string => $column instanceof RawExpression ? $column->get() : $this->escapeIdentifier($column),
            $builder->getColumns()
        );

        $sql = 'SELECT ' . implode(', ', $columns)
            . ' FROM ' . $this->escapeIdentifier($builder->getTable());

        foreach ($builder->getJoins() as $join) $sql .= ' ' . $join->toSql();
        if ($builder->hasWhere()) $sql .= ' WHERE ' . $builder->getWhere()->toSql($this);
        if ($builder->hasGroupBy()) $sql .= ' GROUP BY ' . $builder->getGroupBy()->toSql($this);
        if ($builder->hasHaving()) $sql .= ' HAVING ' . $builder->getHaving()->toSql($this);
        if ($builder->hasOrderBy()) $sql .= ' ORDER BY ' . $builder->getOrderBy()->toSql($this);
        if ($builder->hasLimit()) $sql .= $this->limitSql($builder);

        return ['sql' => $sql, 'params' => $builder->getBindings()];
    }

    public function compileInsert(QueryBuilder $builder): array
    {
        $rows = $builder->getInsertRows();
        if ($rows === []) {
            throw new \RuntimeException('INSERT requires data; call insert() first.');
        }

        $columns = array_map([$this, 'escapeIdentifier'], $builder->getInsertColumns());

        $tuples = [];
        $params = [];
        foreach ($rows as $row) {
            $tuples[] = '(' . implode(', ', array_map(
                function (mixed $value) use (&$params): string {
                    return $this->valueSql($value, $params);
                },
                $row
            )) . ')';
        }

        $sql = 'INSERT INTO ' . $this->escapeIdentifier($builder->getTable())
            . ' (' . implode(', ', $columns) . ') VALUES '
            . implode(', ', $tuples);

        return ['sql' => $sql, 'params' => $params];
    }

    /**
     * SQL for one written value: a RawExpression as written, anything else bound onto $params.
     */
    private function valueSql(mixed $value, array &$params): string
    {
        if ($value instanceof RawExpression) {
            return $value->get();
        }

        $params[] = $value;
        return '?';
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: string[], 1: array} `col = ?` or `col = <raw SQL>` pieces and their bound params.
     */
    private function assignments(array $data): array
    {
        $parts = [];
        $params = [];

        foreach ($data as $column => $value) {
            $parts[] = $this->escapeIdentifier((string) $column) . ' = ' . $this->valueSql($value, $params);
        }

        return [$parts, $params];
    }

    /**
     * @param callable(string): string $copyExpression Turns an escaped column into the dialect's "value being inserted" expression.
     * @return array{0: string[], 1: array} Assignments and their bound params.
     */
    protected function upsertAssignments(QueryBuilder $builder, callable $copyExpression): array
    {
        $upsert = $builder->getUpsert();
        if ($upsert === null) {
            throw new \RuntimeException('UPSERT requires data; call upsert() first.');
        }

        $parts = [];

        foreach ($upsert['copy'] as $column) {
            $escaped = $this->escapeIdentifier($column);
            $parts[] = "{$escaped} = " . $copyExpression($escaped);
        }

        [$set, $params] = $this->assignments($upsert['set']);

        return [[...$parts, ...$set], $params];
    }

    public function escapeIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier);

        if ($trimmed === '*') {
            return '*';
        }

        if (preg_match('/\s+as\s+/i', $trimmed) === 1) {
            [$base, $alias] = preg_split('/\s+as\s+/i', $trimmed, 2);
            return $this->escapeIdentifier($base) . ' AS ' . $this->escapeIdentifier($alias);
        }

        return implode('.', array_map(
            fn(string $segment): string => $segment === '*' ? '*' : $this->quoteSegment(trim($segment)),
            explode('.', $trimmed)
        ));
    }

    public function compileLimitOffset(int $limit, ?int $offset): string
    {
        return " LIMIT {$limit}" . ($offset !== null ? " OFFSET {$offset}" : '');
    }

    protected function limitSql(QueryBuilder $builder): string
    {
        $limit = $builder->getLimit();

        return $this->compileLimitOffset($limit->getLimit(), $limit->getOffset());
    }

    /**
     * Refuse an UPDATE/DELETE that could touch more rows than the builder describes.
     *
     * @throws \LogicException When the builder has clauses the statement cannot express.
     * @throws \RuntimeException When the builder has no WHERE clause.
     */
    protected function requireSafeWrite(QueryBuilder $builder, string $verb): void
    {
        $unsupported = array_keys(array_filter([
            'join()' => $builder->getJoins() !== [],
            'groupBy()' => $builder->hasGroupBy(),
            'having()' => $builder->hasHaving(),
        ]));

        if ($unsupported !== []) {
            throw new \LogicException(
                "{$verb} does not support " . implode(', ', $unsupported) . '. Filter with whereIn() or whereExists() and a subquery.'
            );
        }

        if (!$builder->hasWhere()) {
            throw new \RuntimeException("Unsafe {$verb} without WHERE clause.");
        }
    }

    /**
     * @return array{0: string, 1: array} The SET list for the builder's update data, and its bound params.
     * @throws \RuntimeException When there is nothing to update.
     */
    protected function compileSet(QueryBuilder $builder): array
    {
        $data = $builder->getUpdateData();
        if ($data === []) {
            throw new \RuntimeException('UPDATE requires at least one column.');
        }

        [$parts, $params] = $this->assignments($data);

        return [implode(', ', $parts), $params];
    }
}
