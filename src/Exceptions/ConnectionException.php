<?php

declare(strict_types=1);

namespace ZQuery\Exceptions;

class ConnectionException extends ZQueryException
{
    public function __construct(
        string $driverMessage,
        private readonly ?string $sqlState = null,
        int $driverCode = 0
    ) {
        parent::__construct("Connection failed: " . $driverMessage, $driverCode);
    }

    public function getSqlState(): ?string
    {
        return $this->sqlState;
    }
}
