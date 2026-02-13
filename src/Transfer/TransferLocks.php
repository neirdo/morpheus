<?php

namespace Morpheus\Transfer;

use Closure;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use InvalidArgumentException;
use Morpheus\Exceptions\LockExpired;
use Morpheus\Guest;
use Throwable;

/**
 * The cache locks that keep two transfers of the same guest or user apart.
 * Inside a transaction the app opened, they are held until it ends, and a
 * later transfer inside it reuses them.
 *
 * @internal
 */
final class TransferLocks
{
    /** @var array<string, Lock> */
    private array $held = [];

    private readonly LockProvider $provider;

    public function __construct(
        Repository $store,
        string $storeName,
        private readonly OpenTransactions $transactions,
        private readonly int $seconds,
        private readonly int $waitSeconds,
    ) {
        $provider = $store->getStore();

        if (! $provider instanceof LockProvider) {
            throw new InvalidArgumentException("The [{$storeName}] cache store can't hold locks; set morpheus.lock_store to one that can.");
        }

        if ($seconds < 1) {
            throw new InvalidArgumentException('morpheus.lock_seconds must be at least 1.');
        }

        if ($waitSeconds < 0) {
            throw new InvalidArgumentException("morpheus.lock_wait_seconds can't be negative.");
        }

        $this->provider = $provider;
    }

    /**
     * Runs $callback holding the guest and destination locks. The
     * callback gets a check to call last before its transaction commits: it
     * throws LockExpired if another process may have taken a lock meanwhile.
     * The locks are released once the open transactions on $connections end.
     *
     * @template T
     *
     * @param  list<int|string>  $userIds
     * @param  list<string>  $connections
     * @param  Closure(Closure(): void): T  $callback
     * @return T
     *
     * @throws LockTimeoutException
     * @throws LockExpired
     */
    public function holding(Guest $guest, array $userIds, array $connections, Closure $callback): mixed
    {
        $keys = self::lockKeys($guest, $userIds);
        $taken = [];

        try {
            foreach ($keys as $key) {
                if (isset($this->held[$key])) {
                    $this->assertOwned($this->held[$key]);

                    continue;
                }

                $lock = $this->provider->lock("morpheus:{$key}", $this->seconds);
                $lock->block($this->waitSeconds);
                $this->held[$key] = $taken[$key] = $lock;
            }

            $result = $callback(fn () => $this->assertHolding($keys));
        } catch (Throwable $e) {
            $this->release($taken);

            throw $e;
        }

        $this->transactions->whenEnded(
            $connections,
            fn () => $this->releaseReportingExpired($taken),
            fn () => $this->release($taken),
        );

        return $result;
    }

    /**
     * The guest lock stops two users claiming one guest; the user locks stop
     * two guests merging into the same records at once. The guest comes first
     * and the users in order, so two transfers can't wait on each other.
     *
     * @param  list<int|string>  $userIds
     * @return list<string>
     */
    private static function lockKeys(Guest $guest, array $userIds): array
    {
        $userKeys = array_unique(array_map(fn (int|string $userId) => "user:{$userId}", $userIds));
        sort($userKeys);

        return ['guest:'.hash('sha256', $guest->id), ...$userKeys];
    }

    /**
     * @param  list<string>  $keys
     *
     * @throws LockExpired
     */
    private function assertHolding(array $keys): void
    {
        foreach ($keys as $key) {
            $this->assertOwned($this->held[$key]);
        }
    }

    /**
     * @throws LockExpired
     */
    private function assertOwned(Lock $lock): void
    {
        if (! self::isOwned($lock)) {
            throw new LockExpired($this->seconds);
        }
    }

    /**
     * The app's transaction can't be stopped from committing any more, so a
     * lock that expired before it did is reported.
     *
     * @param  array<string, Lock>  $locks
     */
    private function releaseReportingExpired(array $locks): void
    {
        if (array_filter($locks, fn (Lock $lock) => ! self::isOwned($lock)) !== []) {
            report(new LockExpired($this->seconds));
        }

        $this->release($locks);
    }

    /**
     * Each driver's release() only frees a lock this process still owns.
     *
     * @param  array<string, Lock>  $locks
     */
    private function release(array $locks): void
    {
        foreach ($locks as $key => $lock) {
            unset($this->held[$key]);
            $lock->release();
        }
    }

    /**
     * Locks of drivers that don't extend Laravel's base lock can't be asked.
     */
    private static function isOwned(Lock $lock): bool
    {
        return ! $lock instanceof CacheLock || $lock->isOwnedByCurrentProcess();
    }
}
