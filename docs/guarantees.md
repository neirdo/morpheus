# Transfer guarantees

These guarantees apply to the built-in strategies with transactions enabled. The [recipes](recipes.md) show how to configure common cases.

| Operation | What the application can rely on |
| --- | --- |
| Claim | A transfer selects records with the guest ID and a null user column, within each model’s transfer query. Already claimed records stay with their owner. |
| Move | The default strategy updates ownership in bulk. It skips individual model events. |
| Merge | The database compares stored match columns, including its collation. Null matches null. A soft-deleted record never absorbs a live one. A cancelled save or deletion fails the transfer. |
| Retry | After a successful transfer, repeating it on unchanged data moves and merges zero records. New guest records remain eligible. An empty transfer can still dispatch an event. |
| Preview | With unchanged inputs, deterministic rules and the same database snapshot, the built-in strategies predict moved and merged counts. A preview takes no locks and cannot predict write failures. |
| Custom handler | The report counts rows handed to the handler. The handler is responsible for completing ownership changes and making retries safe. |

## What rolls back

A failed write before commit rolls back transactional changes on that connection. Keep a model and its related records on the same connection. Connections commit separately. If a later commit fails, earlier commits can persist. With transactions disabled even a single model can be partially transferred. See [Databases](databases.md#several-connections).

A database rollback cannot undo a notification, payment or remote request. Keep field resolvers free of side effects because previews run them too. Use [post-commit events](transfers.md#events) for follow-up work. Deduplicate external effects in the application. An event listener can fail after the database has committed.

## Concurrent transfers

A guest lock serializes competing claims. A lock per destination ID serializes transfers into the same user or team. A waiting transfer can time out. All workers must use a shared lock store with a lifetime longer than the entire operation, including any surrounding transaction. See [lock settings](transfers.md#locks).

These locks coordinate Morpheus transfers. Ordinary application writes do not acquire them. A cart edit during login or an in-flight guest request can race with the transfer. Coordinate conflicting edits in the application and enforce business uniqueness in the database. A preview reserves nothing.

## Credentials and records

A guest token gives access to unclaimed records. Expiration and client cleanup do not delete stored records. Use [guest cleanup](models.md#abandoned-guest-records) for retention. Limit historical queries to trusted code and apply [authorization](models.md#authorization) on every record route.
