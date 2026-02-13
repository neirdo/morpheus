<?php

namespace Morpheus\Transfer;

use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Collection;

/**
 * The database transactions open around a transfer, and what runs when they end.
 *
 * @internal
 */
final readonly class OpenTransactions
{
    public function __construct(
        private DatabaseTransactionsManager $manager,
    ) {}

    /**
     * The connections with an open transaction.
     *
     * @return list<string>
     */
    public function connections(): array
    {
        $connections = $this->pending()->map(fn (DatabaseTransactionRecord $transaction) => $transaction->connection)->all();

        return array_values(array_unique($connections));
    }

    /**
     * Runs $committed once the transactions open on $connections have all
     * committed, at once if none is open; or $rolledBack, once, if one of them
     * rolls back.
     *
     * @param  list<string>  $connections
     */
    public function whenEnded(array $connections, Closure $committed, ?Closure $rolledBack = null): void
    {
        $open = $this->pending()->whereIn('connection', $connections);

        if ($open->isEmpty()) {
            $committed();

            return;
        }

        $perConnection = $open->keyBy('connection');
        $waitingFor = $perConnection->count();
        $ended = false;

        $commit = function () use (&$ended, &$waitingFor, $committed) {
            if (! $ended && --$waitingFor === 0) {
                $ended = true;
                $committed();
            }
        };

        $rollBack = function () use (&$ended, $rolledBack) {
            if (! $ended) {
                $ended = true;

                if ($rolledBack !== null) {
                    $rolledBack();
                }
            }
        };

        $perConnection->each(fn (DatabaseTransactionRecord $transaction) => $transaction->addCallback($commit));

        // On every level: before Laravel 13.21, a committed savepoint's rollback
        // callbacks are dropped when its parent rolls back.
        $open->each(fn (DatabaseTransactionRecord $transaction) => $transaction->addCallbackForRollback($rollBack));
    }

    /**
     * @return Collection<int, DatabaseTransactionRecord>
     */
    private function pending(): Collection
    {
        return $this->manager->callbackApplicableTransactions();
    }
}
