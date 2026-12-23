<?php

declare(strict_types=1);

namespace ZQuery\Connection;

use LogicException;
use mysqli;
use mysqli_result;
use ZQuery\Exceptions\ConnectionException;

/**
 * Runs SQL without preparing it, for commands MySQL refuses to prepare (SAVEPOINT and others).
 *
 * @internal Returned via StatementInterface; not part of the public API.
 */
final class MysqliDirectStatement implements StatementInterface
{
    private ?mysqli_result $result = null;
    private int $affectedRows = 0;

    public function __construct(
        private readonly mysqli $mysqli,
        private readonly string $sql
    ) {
    }

    public function bind(array $params): void
    {
        if ($params !== []) {
            throw new LogicException('An unprepared statement cannot take parameters.');
        }
    }

    public function execute(): void
    {
        $result = $this->mysqli->query($this->sql);
        if ($result === false) {
            throw new ConnectionException($this->mysqli->error, $this->mysqli->sqlstate, $this->mysqli->errno);
        }

        $this->affectedRows = (int) $this->mysqli->affected_rows;
        $this->result = $result instanceof mysqli_result ? $result : null;
    }

    public function fetch(): ?array
    {
        return $this->result?->fetch_assoc() ?: null;
    }

    public function fetchAll(): array
    {
        return $this->result?->fetch_all(MYSQLI_ASSOC) ?? [];
    }

    public function rowCount(): int
    {
        return $this->affectedRows;
    }
}
