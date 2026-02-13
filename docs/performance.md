# Transfer performance

Use the default move when every record can stand on its own. It performs one bulk update per model. Declaring a merge rule changes the cost because Eloquent fires events for individual saves and deletions.

## What a merge reads

- `onePerUser()` loads guest rows and looks up the live destination once. Without a destination, the first live guest row becomes the destination.
- `uniqueBy()` loads guest rows, then groups them in the database with `DENSE_RANK`. A correlated lookup selects a matching user key per guest row. Matched user records load in batches of 500. The database handles collations and null comparisons.
- MongoDB, older SQL engines without window functions, joins and custom projections use individual lookups. Custom scopes, relationships, observers and resolvers can add queries.

A preview performs matching and field resolution too. Merge memory grows with the number of guest rows and matched destinations. The planner holds the models until the operation finishes. Sorting guest rows by change time and key takes O(n log n) comparisons. Keep very large imports out of interactive login requests. A [custom handler](rules.md#using-hand-the-records-over-yourself) can process bounded batches when your domain permits it.

## Indexes

Index the guest ID for selection. The `guestId()` migration helper already does this. For a cart matched by product and variant, start with a composite index on `(user_id, product_id, variant_id)`. Include tenant restrictions where applicable. Use a unique index only when it expresses the business rule, and account for [soft deletes](rules.md#model-events-and-soft-deletes) and nullable columns. Check the query plan on production-sized data. A small query count can still include many index probes.

## Reproduce the benchmark

From a checkout with development dependencies, run against a disposable test database. The test harness drops tables before each case. With no database environment overrides it uses in-memory SQLite.

```bash
DB_CONNECTION=sqlite XDEBUG_MODE=off vendor/bin/phpunit tests/Benchmarks/TransferBenchmark.php
```

The benchmark uses a single cart model, 100 and 1,000 guest rows, and no application observers. It measures the transfer alone, checks final ownership and total quantity, and prints query count, total bound parameters, elapsed time and incremental peak PHP memory.

The following measurements come from one local run with 1,000 guest rows on PHP 8.6.0, Laravel 13.48 and SQLite 3.55. Network latency, indexes and observers can change the timings substantially.

| Scenario | Queries | Bindings | Time in ms | Peak MiB |
| --- | ---: | ---: | ---: | ---: |
| Bulk move | 1 | 3 | 1.1 | 0.02 |
| One record per user | 1,002 | 1,005 | 24.4 | 1.60 |
| Distinct products, empty account | 1,002 | 3,003 | 77.1 | 2.33 |
| Every product already in the account | 2,004 | 4,005 | 115.4 | 3.53 |

Profile your slowest realistic transfer before setting [lock duration](transfers.md#locks). Include the time spent inside any surrounding transaction.
