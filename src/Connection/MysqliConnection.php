<?php

declare(strict_types=1);

namespace ZQuery\Connection;

use mysqli;
use ZQuery\Exceptions\QueryException;

class MysqliConnection implements ConnectionInterface
{
    /** ER_UNSUPPORTED_PS: the command cannot be prepared. MySQL returns it for SAVEPOINT, MariaDB does not. */
    private const UNSUPPORTED_PREPARED = 1295;

    private mysqli $mysqli;

    public function __construct(mysqli $mysqli)
    {
        $this->mysqli = $mysqli;
    }

    public function prepare(string $sql): StatementInterface
    {
        $stmt = $this->mysqli->prepare($sql);
        if (!$stmt) {
            throw new QueryException($sql, [], $this->mysqli->error, $this->mysqli->sqlstate, $this->mysqli->errno);
        }

        return new MysqliStatement($stmt);
    }

    public function execute(string $sql, array $params = []): StatementInterface
    {
        try {
            return $this->run($this->prepare($sql), $params);
        } catch (\Throwable $e) {
            if ($params !== [] || $e->getCode() !== self::UNSUPPORTED_PREPARED) {
                throw $this->wrap($sql, $params, $e);
            }
        }

        try {
            return $this->run(new MysqliDirectStatement($this->mysqli, $sql), []);
        } catch (\Throwable $e) {
            throw $this->wrap($sql, $params, $e);
        }
    }

    private function run(StatementInterface $stmt, array $params): StatementInterface
    {
        $stmt->bind($params);
        $stmt->execute();

        return $stmt;
    }

    private function wrap(string $sql, array $params, \Throwable $e): QueryException
    {
        return $e instanceof QueryException ? $e : QueryException::fromThrowable($sql, $params, $e);
    }

    public function beginTransaction(): void
    {
        $this->mysqli->begin_transaction();
    }

    public function commit(): void
    {
        $this->mysqli->commit();
    }

    public function rollBack(): void
    {
        $this->mysqli->rollback();
    }

    public function lastInsertId(): string|int
    {
        return $this->mysqli->insert_id;
    }

    public function isConnected(): bool
    {
        try {
            $this->mysqli->query('SELECT 1');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
