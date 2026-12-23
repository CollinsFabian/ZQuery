<?php

declare(strict_types=1);

namespace ZQuery\Exceptions;

/**
 * A statement failed. getCode() is the driver's error number (MySQL: 1062 duplicate key,
 * 1213 deadlock), or 0 when the driver gave none. PostgreSQL has no useful error numbers,
 * so check getSqlState() there. getPrevious() is the original driver exception, if any.
 */
class QueryException extends ZQueryException
{
    public function __construct(
        private readonly string $sql,
        private readonly array $params,
        string $driverMessage,
        private readonly ?string $sqlState = null,
        int $driverCode = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct(
            "Query failed: $driverMessage. SQL: $sql. Params: " . json_encode($params),
            $driverCode,
            $previous
        );
    }

    public static function fromThrowable(string $sql, array $params, \Throwable $e): self
    {
        [$sqlState, $driverCode] = match (true) {
            $e instanceof \PDOException => [$e->errorInfo[0] ?? null, (int) ($e->errorInfo[1] ?? 0)],
            $e instanceof \mysqli_sql_exception => [$e->getSqlState(), $e->getCode()],
            $e instanceof ConnectionException => [$e->getSqlState(), $e->getCode()],
            default => [null, 0],
        };

        return new self($sql, $params, $e->getMessage(), $sqlState, $driverCode, $e);
    }

    public function getSql(): string
    {
        return $this->sql;
    }

    public function getParams(): array
    {
        return $this->params;
    }

    /**
     * Five-character SQLSTATE, e.g. '23000' (MySQL) or '23505' (PostgreSQL) for a duplicate key.
     */
    public function getSqlState(): ?string
    {
        return $this->sqlState;
    }
}
