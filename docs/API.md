# ZQuery API Reference

Requires PHP 8.2 or newer. Namespace root: `ZQuery\`.

## Setup

```php
new ZQuery(
    PDO|mysqli|ConnectionInterface $connection,
    ?GrammarInterface $grammar = null,   // default: MysqlGrammar
    string $prefix = '',
    bool|callable $log = false
);
```

```php
$zq = new ZQuery($mysqli);                                // mysqli
$zq = new ZQuery($pdo, prefix: 'app_');                   // PDO with a table prefix
$zq = new ZQuery($pdo, new PostgresGrammar(), log: true);
```

| Argument | Description |
| --- | --- |
| `$connection` | Your connected `mysqli` or `PDO`. ZQuery picks the engine from its type. A `ConnectionInterface` implementation is used as is. |
| `$grammar` | `MysqlGrammar` (default) or `PostgresGrammar`. |
| `$prefix` | Prepended to every name passed to `table()`. |
| `$log` | `true`, or `callable(string $sql, array $params, float $ms)`. See [Logging](#logging). |

ZQuery uses the connection you give it and never opens or closes one. Turn on exceptions in your driver (`PDO::ERRMODE_EXCEPTION`, or `MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT`).

## ZQuery

| Method | Description |
| --- | --- |
| `table(string $table): QueryBuilder` | Start a query. Returns a new builder each call. |
| `raw(string $sql): RawExpression` | Wrap SQL that must not be escaped (see [Raw expressions](#raw-expressions)). |
| `statement(string $sql, array $params = [])` | Run SQL with `?` placeholders. Returns a statement with `fetch()`, `fetchAll()` and `rowCount()`. |
| `transaction(callable $callback): mixed` | Run the callback in a transaction and return its result. |
| `getConnection()` | The connection. Use it for `lastInsertId()` and `isConnected()`. |
| `getGrammar()` | The active grammar. |
| `beginTransaction()` / `commit()` / `rollBack()` | Manual transaction control. See [Manual transactions](#manual-transactions). |

### transaction()

Commits when the callback returns, and rolls back and rethrows when it throws. The callback receives the `ZQuery` instance and is never rebound, so `$this` inside it is whatever it was where you wrote the closure:

```php
$zq->transaction(function (ZQuery $db) {
    $db->table('users')->where('id', '=', 10)->update(['status' => 'disabled'])->executeUpdate();
});

$affected = $zq->transaction(fn (ZQuery $db) => $db->table('orders')->insert(['total' => 10])->executeInsert());
```

Nested calls create savepoints, so an exception in an inner block rolls back only that block. If the rollback itself fails, you still get the original exception. In MySQL, DDL statements (`CREATE`, `ALTER`, ...) commit implicitly.

### Manual transactions

```php
$zq->beginTransaction();
try {
    $zq->table('accounts')->where('id', '=', 1)->update(['balance' => 90])->executeUpdate();
    $zq->commit();
} catch (\Throwable $e) {
    $zq->rollBack();
    throw $e;
}
```

These share the nesting counter with `transaction()`, so mixing them is safe: a nested `beginTransaction()` or `transaction()` creates a savepoint, and `commit()` / `rollBack()` close the innermost level. `commit()` and `rollBack()` throw `LogicException` when no transaction is open. Prefer `transaction()` when you can, since it cannot leave a transaction open. Queries run through your own `mysqli` or `PDO` join the transaction, because it lives on the connection. Starting a transaction directly on that `mysqli` or `PDO` is outside ZQuery's counter, so do not combine the two for one flow.

## QueryBuilder

Methods return the builder, so calls chain in any order. Column and table names are escaped for the active database, and `col as alias` is supported.

### Select

| Method | Description |
| --- | --- |
| `select(array $columns = ['*'])` | Set the columns. Strings are escaped, `RawExpression` values are used as written. |
| `addSelect(array $columns)` | Add columns to the selection. |

### Joins

`join($table, $first, $operator, $second, $type = 'INNER')`, `leftJoin(...)`, `rightJoin(...)`

```php
$zq->table('users')->leftJoin('profiles', 'profiles.user_id', '=', 'users.id');
// SELECT * FROM `users` LEFT JOIN `profiles` ON `profiles`.`user_id` = `users`.`id`
```

Types: `INNER`, `LEFT`, `RIGHT`, `FULL` (MySQL has no `FULL JOIN`). An unsupported type or operator throws `InvalidArgumentException`.

### Filtering

| Call | Result |
| --- | --- |
| `where('age', '>', 18)` | `` `age` > ? `` |
| `where('status', null, 'active')` | `` `status` = ? `` (operator defaults to `=`) |
| `where(['status' => 'active', 'role' => 'admin'])` | equality on each key, joined with AND |
| `where([['id', '>', 5], ['age', '<', 30]])` | list of `[column, operator, value]` |
| `where(fn ($q) => ...)` | a parenthesised group |
| `orWhere(...)` | same forms as `where()`, joined with OR |
| `where('hits', '>', $zq->raw('max_hits'))` | raw SQL as the value |
| `where('score', '=', $query)` | a [subquery](#subqueries) as the value |
| `whereIn($col, $values)` / `whereNotIn(...)` | `IN (?, ?, ...)` / `NOT IN (...)`. `$values` is a list or a subquery. An empty array throws `InvalidArgumentException`. |
| `whereBetween($col, $from, $to)` / `whereNotBetween(...)` | `BETWEEN ? AND ?`, both ends included |
| `whereColumn($first, $operator, $second)` | compares two columns |
| `whereExists($query)` / `whereNotExists($query)` | `EXISTS (subquery)` |
| `whereRaw($sql, $bindings = [])` | SQL as written, in parentheses, with a value per `?` |
| `whereNull($col)` / `whereNotNull($col)` | `IS NULL` / `IS NOT NULL` |

Every `where...` method has an `orWhere...` variant, such as `orWhereIn()` and `orWhereRaw()`.

`orWhere()` with an array or closure makes one group, so its members stay AND-ed:

```php
$zq->table('users')
    ->where('tenant_id', '=', 7)
    ->where(fn ($q) => $q->where('role', '=', 'admin')->orWhere('role', '=', 'owner'))
    ->orWhere(['vip' => 1, 'banned' => 0])
    ->compileSelect();
// WHERE `tenant_id` = ? AND (`role` = ? OR `role` = ?) OR (`vip` = ? AND `banned` = ?)
```

`AND` binds tighter than `OR`: `where(a)->where(b)->orWhere(c)` means `(a AND b) OR c`. Put an `orWhere` inside a group when other conditions (tenant, soft delete, permissions) must always apply.

A `null` value compiles to `IS NULL` with `=`, and to `IS NOT NULL` with `!=` or `<>`. Check values that must not be null before you filter on them: `where('reset_token', '=', $token)` with a null `$token` matches every row that has no token.

`NOT IN` matches nothing when its list contains a `NULL`. `whereNotIn()` rejects a null in an array. For a subquery on a nullable column, add `whereNotNull()` to it.

### Subqueries

Pass a builder where a value is expected. It is compiled at that moment, so later changes to it have no effect on the outer query.

```php
$banned = $zq->table('bans')->select(['user_id'])->where('active', '=', 1);
$zq->table('users')->whereIn('id', $banned)->executeDelete();

$paid = $zq->table('orders')
    ->select([$zq->raw('1')])
    ->whereColumn('orders.user_id', '=', 'users.id')
    ->where('status', '=', 'paid');
$zq->table('users')->whereExists($paid)->get();
```

MySQL rejects `LIMIT` inside an `IN` subquery, and does not let `UPDATE` or `DELETE` read the table it is changing in a subquery.

### Grouping and ordering

| Method | Description |
| --- | --- |
| `groupBy($col)` / `groupByMany(array $cols)` | Add `GROUP BY` columns. |
| `having($col, $operator, $value)` | Add a `HAVING` condition (AND only). The column can be a select alias. |
| `havingRaw($sql, $bindings = [])` | SQL as written: `havingRaw('COUNT(*) > ?', [5])`. |
| `orderBy($col, $direction = 'ASC')` | `ASC` or `DESC`, in any case. Anything else throws `InvalidArgumentException`. |
| `orderByRaw($sql, $bindings = [])` | SQL as written, including the direction. |
| `latest($col = 'created_at')` / `oldest(...)` | `orderBy` with `DESC` / `ASC`. |
| `limit(int $limit, ?int $offset = null)` | `LIMIT n OFFSET m`. Replaces an earlier limit. |

### Reading

These methods leave the builder unchanged, so you can reuse it.

| Method | Returns |
| --- | --- |
| `get(array $columns = ['*'])` | All matching rows. |
| `first(array $columns = ['*'])` | The first row, or `null`. |
| `value(string $column)` | One column of the first row, or `null`. |
| `exists()` | `bool`. |
| `count(string $column = '*')` | `int`. Ignores `orderBy()` and `limit()`. With `groupBy()` it counts the first group only. |
| `pluck(string $column)` | A list of one column across all rows. |

### Writing

| Method | Description |
| --- | --- |
| `insert(array $data)` | Set the data: one row (`['col' => value]`) or a list of rows. All rows need the same columns. |
| `executeInsert(): int` | Run the insert. Returns the number of inserted rows. |
| `insertGetId(): int\|string` | Insert one row and return its generated id. Throws `LogicException` for several rows. |
| `update(array $data)` | Set `column => value` pairs. |
| `executeUpdate(): int` | Run the update on rows matched by `where()`. Returns affected rows. |
| `executeDelete(): int` | Delete rows matched by `where()`. Returns affected rows. |
| `upsert(array $data, string\|array $uniqueBy, ?array $update = null)` | Like `insert()`, but updates the row when a unique key exists. |
| `executeUpsert(): int` | Run the upsert. Returns affected rows. |

- `upsert()` takes one row or a list of rows. `$uniqueBy` names the unique column(s). `$update` is a list of columns to copy from the inserted row (`['qty']`), `column => value` pairs to set (`['seen_at' => $now]`), or `column => $zq->raw('...')` for raw SQL (`['hits' => $zq->raw('hits + 1')]`). Left out, every inserted column except `$uniqueBy` is copied.
- On MySQL, `executeUpsert()` counts 1 per inserted row, 2 per updated row and 0 per unchanged row. PostgreSQL counts each inserted or updated row once.
- `compileUpsert()` returns the SQL and params without running anything.

```php
$zq->table('users')->insert([
    ['email' => 'a@example.com', 'status' => 'active'],
    ['email' => 'b@example.com', 'status' => 'pending'],
])->executeInsert();
// INSERT INTO `users` (`email`, `status`) VALUES (?, ?), (?, ?)
```

- `update` and `delete` throw `RuntimeException` without a `WHERE` clause. To change every row, use `statement()`.
- `update` and `delete` throw `LogicException` when the builder has `join()`, `groupBy()` or `having()`. Filter with `whereIn()` or `whereExists()` and a subquery instead.
- MySQL allows 65,535 placeholders per statement (rows x columns). Split large imports with `array_chunk()`.
- `insertGetId()` returns an `int` for numeric ids. On PostgreSQL with PDO, use `statement('INSERT ... RETURNING id', ...)` instead.
- On MySQL, use `limit()` without an offset in `update` and `delete`.

### Inspecting SQL

`toSql()` returns the SELECT string. `compileSelect()`, `compileInsert()`, `compileUpdate()` and `compileDelete()` return `['sql' => ..., 'params' => [...]]` without touching the database.

### Cloning

`clone $builder` gives an independent copy:

```php
$active = $zq->table('users')->where('status', '=', 'active');
$admins = (clone $active)->where('role', '=', 'admin');
```

## Raw Expressions

`$zq->raw($sql)` (or `new \ZQuery\Query\RawExpression($sql)`) marks SQL that is used as written. It works in `select()` and `addSelect()`, and as a value in `where()`, `insert()`, `update()` and `upsert()`.

```php
$zq->table('orders')->select(['user_id', $zq->raw('SUM(total) AS spent')])->groupBy('user_id')->get();
$zq->table('posts')->where('id', '=', 5)->update(['hits' => $zq->raw('hits + 1')])->executeUpdate();
```

## Safety

- Values are always sent as bound parameters.
- Table and column names are escaped. If a column name comes from user input, check it against an allow-list first.
- Operators must be one of `=`, `<`, `>`, `<=`, `>=`, `<>`, `!=`, `<=>`, `LIKE`, `NOT LIKE`. Anything else throws `InvalidArgumentException`.
- SQL given to `raw()`, `statement()`, `whereRaw()`, `havingRaw()` and `orderByRaw()` is sent unchanged. Never build it from user input.

## Logging

```php
// Built-in log
$zq = new ZQuery($mysqli, log: true);
\ZQuery\Utils\QueryLogger::dump();    // also: ::all(), ::clear()

// Your own callback
$zq = new ZQuery(
    $pdo,
    log: fn (string $sql, array $params, float $ms) => error_log(sprintf('%.2fms %s', $ms, $sql))
);
```

Every statement is logged, including failed ones. Parameters are not masked, so avoid logging them when they can hold secrets. `QueryLogger` keeps entries until the process ends, so call `clear()` in long-running workers.

## Exceptions

| Exception | When |
| --- | --- |
| `ZQuery\Exceptions\QueryException` | A statement fails. The message includes the SQL and parameters, so avoid showing it to end users. |
| `ZQuery\Exceptions\ConnectionException` | The connection is unavailable. |
| `InvalidArgumentException` | Bad operator, join type or sort direction, empty `whereIn()`, or mismatched insert rows. |
| `LogicException` | `update` or `delete` with joins or grouping, or unbalanced transaction calls. |
| `RuntimeException` | `update` or `delete` without `WHERE`, or `update` without columns. |

`QueryException` keeps the driver's details:

| Method | Returns |
| --- | --- |
| `getCode()` | Driver error number, or 0. MySQL: `1062` duplicate key, `1213` deadlock. |
| `getSqlState()` | SQLSTATE or `null`. Use this on PostgreSQL: `23505` duplicate key, `40P01` deadlock. |
| `getSql()` / `getParams()` | The failed statement. |
| `getPrevious()` | The original `mysqli_sql_exception` or `PDOException`. |

```php
try {
    $zq->table('users')->insert(['email' => $email])->executeInsert();
} catch (QueryException $e) {
    if ($e->getCode() !== 1062) throw $e;
    // email already taken
}
```

## Limits

- No `UNION`, and no subqueries in `select()`, `join()` or `table()`. Use `statement()`.
- `having()` supports AND only.
- The table prefix applies to names passed to `table()`, not to joined tables or raw SQL.
- `getConnection()->lastInsertId()` returns `0` after any later query. Use `insertGetId()` to avoid this.
