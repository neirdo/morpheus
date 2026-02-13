<?php

namespace Morpheus\Transfer;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Morpheus\Events\GuestTransferred;
use Morpheus\Exceptions\TransferFailed;
use Morpheus\Guest;
use Morpheus\Identity\VisitorState;
use Morpheus\Ownership\ModelOwnership;
use Morpheus\TransferCount;
use Morpheus\TransferReport;
use Morpheus\TransferRules;
use Throwable;

/**
 * @internal
 */
final readonly class Transferor
{
    public function __construct(
        private ModelFinder $models,
        private TransferLocks $locks,
        private OpenTransactions $openTransactions,
        private VisitorState $visitor,
        private Dispatcher $events,
        private DatabaseManager $db,
        private bool $transactions,
    ) {}

    /**
     * @throws TransferFailed
     */
    public function transfer(Guest $guest, Authenticatable $user): TransferReport
    {
        return $this->transferRecords($guest, $user, announceEmpty: true);
    }

    public function preview(Guest $guest, Authenticatable $user): TransferReport
    {
        $transfers = $this->compile($user);
        $counts = [];

        foreach ($transfers as $transfer) {
            $counts[$transfer->model] = $transfer->preview($guest);
        }

        return TransferReport::previewed($guest, ModelOwnership::authIdentifierOf($user), $counts);
    }

    /**
     * @throws TransferFailed
     */
    private function transferRecords(Guest $guest, Authenticatable $user, bool $announceEmpty): TransferReport
    {
        $transfers = $this->compile($user);
        $authId = ModelOwnership::authIdentifierOf($user);
        $connections = $this->connectionsOf($transfers);
        $waitsForCommit = array_intersect($connections, $this->openTransactions->connections()) !== [];

        try {
            $counts = $this->locks->holding(
                $guest,
                array_column($transfers, 'userId'),
                $connections,
                fn (Closure $assertLocksHeld) => $this->inTransactions(
                    $connections,
                    fn () => $this->transferEach($transfers, $guest, $assertLocksHeld),
                ),
            );
        } catch (Throwable $e) {
            throw new TransferFailed($guest, $authId, $e);
        }

        $report = TransferReport::transferred($guest, $authId, $counts);

        if ($report->isEmpty()) {
            // Nothing was written, so no rollback can give the guest records back.
            $this->visitor->forgetTransferred($guest);
        }

        $this->openTransactions->whenEnded($connections, function () use ($guest, $user, $report, $announceEmpty, $waitsForCommit) {
            if ($waitsForCommit) {
                $this->transferRecordsCreatedSince($guest, $user);
            } else {
                $this->visitor->forgetTransferred($guest);
            }

            if ($announceEmpty || ! $report->isEmpty()) {
                $this->events->dispatch(new GuestTransferred($guest, $user, $report));
            }
        });

        return $report;
    }

    /**
     * The guest stays current until the transaction commits, so records it
     * creates meanwhile are tagged with it. They go to the same user before
     * the guest is forgotten, or no client would hold their guest ID. A
     * failure is reported and keeps the guest, as any failed transfer does.
     */
    private function transferRecordsCreatedSince(Guest $guest, Authenticatable $user): void
    {
        if (! $guest->is($this->visitor->guest())) {
            return;
        }

        try {
            $this->transferRecords($guest, $user, announceEmpty: false);
        } catch (TransferFailed $e) {
            report($e);
        }
    }

    /**
     * @return list<ModelTransfer>
     */
    private function compile(Authenticatable $user): array
    {
        $transfers = [];

        foreach ($this->models->models() as $model) {
            $instance = new $model;
            $rules = new TransferRules;
            $instance->transferRules($rules);
            $transfers[] = $rules->compile($instance, $user);
        }

        return $transfers;
    }

    /**
     * @param  list<ModelTransfer>  $transfers
     * @return list<string>
     */
    private function connectionsOf(array $transfers): array
    {
        $connections = array_map(fn (ModelTransfer $transfer) => $transfer->connection ?? $this->db->getDefaultConnection(), $transfers);

        return array_values(array_unique($connections));
    }

    /**
     * @template T
     *
     * @param  list<string>  $connections
     * @param  Closure(): T  $callback
     * @return T
     */
    private function inTransactions(array $connections, Closure $callback): mixed
    {
        if (! $this->transactions) {
            return $callback();
        }

        foreach ($connections as $connection) {
            $callback = fn () => $this->db->connection($connection)->transaction($callback);
        }

        return $callback();
    }

    /**
     * @param  list<ModelTransfer>  $transfers
     * @param  Closure(): void  $assertLocksHeld
     * @return array<class-string, TransferCount>
     */
    private function transferEach(array $transfers, Guest $guest, Closure $assertLocksHeld): array
    {
        $counts = [];

        foreach ($transfers as $transfer) {
            $counts[$transfer->model] = $transfer->transfer($guest);
        }

        $assertLocksHeld();

        return $counts;
    }
}
