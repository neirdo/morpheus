# Contributing

Bug reports and pull requests are welcome on [GitHub](https://github.com/neirdo/morpheus).

## Checks

```bash
composer test     # PHPUnit
composer lint     # Pint, fixes the code style
composer analyse  # PHPStan
```

`composer analyse -- --debug` runs PHPStan in one process.

## Other databases

The default suite uses SQLite in memory. For external databases, use a disposable server. **The SQL suite drops every table in `morpheus_test`. The MongoDB suite drops the entire `morpheus_test` database.**

For MySQL, MariaDB or PostgreSQL, create `morpheus_test` and set `MORPHEUS_TEST_DB_CONNECTION` to `mysql`, `mariadb` or `pgsql`. The defaults are `127.0.0.1`, the driver's standard port, `root` and an empty password. Override them with `MORPHEUS_TEST_DB_HOST`, `MORPHEUS_TEST_DB_PORT`, `MORPHEUS_TEST_DB_USERNAME` and `MORPHEUS_TEST_DB_PASSWORD`.

```bash
MORPHEUS_TEST_DB_CONNECTION=pgsql MORPHEUS_TEST_DB_USERNAME=postgres MORPHEUS_TEST_DB_PASSWORD=secret composer test
```

The MongoDB tests in `tests/Mongo` are a separate test suite, `mongodb`, which `composer test` leaves out. They need `mongodb/laravel-mongodb`, the `mongodb` PHP extension built with OpenSSL, and `MORPHEUS_TEST_MONGODB_URI` pointing at a replica set:

```bash
composer require --dev mongodb/laravel-mongodb
export MORPHEUS_TEST_MONGODB_URI="mongodb://localhost:27017/?replicaSet=rs0&directConnection=true"
vendor/bin/phpunit --testsuite mongodb
```

An extension built without OpenSSL fails with "Could not generate UUID for logical session id"; install `libssl-dev` before `pecl install mongodb`.

Don't commit the `composer.json` change.
