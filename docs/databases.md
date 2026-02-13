# Databases

Morpheus works through Eloquent. In CI, the full test suite runs on SQLite, MySQL 8.4, MariaDB 11 and PostgreSQL 17. A separate suite runs on a MongoDB 8 replica set through [mongodb/laravel-mongodb](https://github.com/mongodb/laravel-mongodb), moving and merging records.

## Matching duplicates

`uniqueBy()` lets the database compare values, so the column's collation decides what counts as equal. With MySQL's default case-insensitive collation, `ABC` and `abc` are duplicates; with PostgreSQL's default, they are not.

## Several connections

When transferred models use different connections, a transfer opens a transaction on each, nested, so a failure before the commits rolls all of them back. The connections aren't committed atomically, though: if one commit fails after another succeeded, the transfer can be left half done. [Rerun it](transfers.md#transactions-and-locks) to finish. Keep transferred models on one connection when you can.

A `transferTo()` inside your own transaction has the same split: a rollback of your transaction doesn't undo the writes on other connections. Automatic transfers wait for your transaction to commit instead; see [Transfers](transfers.md#inside-a-database-transaction).

## Read replicas

Inside its transactions, a transfer reads from the write connection, as Laravel does in any transaction. With `transactions` set to `false`, and in a preview, its reads go to the read connection, which may not have the guest's latest records yet: those are left out, and duplicates can be missed. Read from the write connection in the [transfer query](rules.md#the-transfer-query):

```php
public function newGuestTransferQuery(): Builder
{
    return static::query()->useWritePdo();
}
```

## Cache locks

The transfer [locks](transfers.md#locks) use the `lock_store` cache store. Laravel's `database` store takes a lock by inserting a row on its connection, which is your default database connection unless you set one.

On PostgreSQL, that conflicts with a transfer that runs inside your own transaction, such as a `transferTo()` you call in `DB::transaction()`, or a token login's transfer when every request runs in a transaction:

- The lock row is written inside your transaction, so another request that needs the same lock waits at the database until your transaction ends.
- On Laravel 12, the insert for a lock that is already taken fails, and a failed statement aborts the whole PostgreSQL transaction.

To avoid both, give the store's locks a connection of their own: set `lock_connection` on the `database` store in `config/cache.php` to a second connection to the same database in `config/database.php`. Or use another store for `lock_store`, such as Redis.

## MongoDB

Use [mongodb/laravel-mongodb](https://github.com/mongodb/laravel-mongodb) models with the trait as usual. The differences:

- `$table->guestId()` and `$table->dropGuestId()` do nothing on MongoDB. Create the index yourself, in a migration: `$collection->index('guest_id')`.
- Transactions need a replica set. On a standalone server, set `transactions` to `false`; a failure then keeps what was already transferred.
