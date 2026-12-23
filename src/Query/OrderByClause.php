<?php

declare(strict_types=1);

namespace ZQuery\Query;

use InvalidArgumentException;
use ZQuery\Query\Grammar\GrammarInterface;

/**
 * @internal Built by QueryBuilder; not part of the public API.
 */
final class OrderByClause
{
    private array $orders = [];

    public function add(string $column, string $direction = 'ASC'): self
    {
        $normalized = strtoupper(trim($direction));
        if (!in_array($normalized, ['ASC', 'DESC'], true)) {
            throw new InvalidArgumentException("Unsupported sort direction: {$direction}");
        }

        $this->orders[] = [
            'column' => $column,
            'direction' => $normalized,
        ];
        return $this;
    }

    public function addRaw(string $sql): self
    {
        $this->orders[] = ['sql' => $sql];
        return $this;
    }

    public function toSql(GrammarInterface $grammar): string
    {
        return implode(', ', array_map(
            static fn (array $order): string => $order['sql'] ?? sprintf(
                '%s %s',
                $grammar->escapeIdentifier($order['column']),
                $order['direction']
            ),
            $this->orders
        ));
    }
}
