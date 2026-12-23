<?php

declare(strict_types=1);

/**
 * Runs the PostgreSQL grammar against a real server through PDO. Everything happens in a
 * temporary table, so the database is left untouched.
 *
 * Set ZQUERY_TEST_PG_DSN (e.g. "pgsql:host=127.0.0.1;dbname=test"), ZQUERY_TEST_PG_USER and ZQUERY_TEST_PG_PASS.
 * Skips (exit 0) when the DSN is unset, or fails if ZQUERY_TEST_REQUIRED=1.
 * A server that is configured but unreachable is always an error.
 */

require __DIR__ . '/bootstrap.php';

use ZQuery\Exceptions\QueryException;
use ZQuery\Query\Grammar\PostgresGrammar;
use ZQuery\ZQuery;

$dsn = getenv('ZQUERY_TEST_PG_DSN') ?: '';
if ($dsn === '') {
    echo 'Skipped: ZQUERY_TEST_PG_DSN is not set.' . PHP_EOL;
    exit(getenv('ZQUERY_TEST_REQUIRED') ? 1 : 0);
}

function check(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . PHP_EOL . 'Expected: ' . var_export($expected, true) . PHP_EOL . 'Actual: ' . var_export($actual, true));
    }

    echo "[PASS] pgsql: {$message}" . PHP_EOL;
}

$pdo = new PDO($dsn, getenv('ZQUERY_TEST_PG_USER') ?: null, getenv('ZQUERY_TEST_PG_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$zq = new ZQuery($pdo, new PostgresGrammar());
$zq->statement('CREATE TEMPORARY TABLE zq_stock (sku TEXT PRIMARY KEY, qty INT NOT NULL, seen_at TIMESTAMP NULL)');
$stock = fn() => $zq->table('zq_stock');

check(3, $stock()->insert([
    ['sku' => 'a', 'qty' => 1, 'seen_at' => $zq->raw('NOW()')],
    ['sku' => 'b', 'qty' => 2, 'seen_at' => null],
    ['sku' => 'c', 'qty' => 3, 'seen_at' => null],
])->executeInsert(), 'bulk insert with a raw value');

check(2, $stock()->where('seen_at', '=', null)->count(), 'null equality');
check(['b', 'c'], $stock()->whereBetween('qty', 2, 3)->orderBy('sku')->pluck('sku'), 'between');
check(['c'], $stock()->whereNotIn('sku', ['a', 'b'])->pluck('sku'), 'not in');
check(['c'], $stock()->where('qty', '=', $stock()->select([$zq->raw('MAX(qty)')]))->pluck('sku'), 'scalar subquery');
check(['b', 'a', 'c'], $stock()->orderByRaw('sku = ? DESC', ['b'])->orderBy('sku')->pluck('sku'), 'orderByRaw with a binding');
check(1, $stock()->where('qty', '>', 0)->orderBy('qty', 'DESC')->limit(1)->update(['qty' => $zq->raw('qty + 10')])->executeUpdate(), 'limited raw update');
check([1, 2, 13], $stock()->orderBy('qty')->pluck('qty'), 'only the top row changed');
check(1, $stock()->upsert(['sku' => 'a', 'qty' => 7], 'sku')->executeUpsert(), 'upsert');
check(1, $stock()->whereIn('sku', $stock()->select(['sku'])->where('qty', '=', 7))->executeDelete(), 'delete through a subquery');

$duplicate = null;
try {
    $stock()->insert(['sku' => 'b', 'qty' => 0])->executeInsert();
} catch (QueryException $e) {
    $duplicate = $e->getSqlState();
}
check('23505', $duplicate, 'duplicate key SQLSTATE');

$cause = null;
try {
    $zq->transaction(function () use ($pdo): void {
        $pdo->exec('COMMIT');
        throw new DomainException('cause');
    });
} catch (Throwable $e) {
    $cause = $e->getMessage();
}
check('cause', $cause, 'failed rollback keeps the cause');
check('ok', $zq->transaction(fn() => 'ok'), 'transactions work after a failed rollback');

echo PHP_EOL . 'PostgreSQL tests passed.' . PHP_EOL;
