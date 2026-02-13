<?php

namespace Morpheus\Tests\Feature;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Morpheus\Events\GuestTransferred;
use Morpheus\Exceptions\LockExpired;
use Morpheus\Facades\Morpheus;
use Morpheus\Guest;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\Fixtures\Draft;
use Morpheus\Tests\Fixtures\Note;
use Morpheus\Tests\Fixtures\Profile;
use Morpheus\Tests\Fixtures\User;
use Morpheus\Tests\TestCase;
use Morpheus\TransferRules;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class TransferSafetyTest extends TestCase
{
    public function test_a_failure_rolls_back_every_connection(): void
    {
        Event::fake([GuestTransferred::class]);
        $user = $this->user();
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->using(fn () => throw new RuntimeException('Boom')));

        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        Note::create(['visitor_id' => self::GUEST, 'body' => 'b']);
        Profile::create(['guest_id' => self::GUEST]);

        $failure = $this->transferFailure($user);

        $this->assertSame('Boom', $failure->getPrevious()?->getMessage());
        $this->assertNull(Draft::sole()->user_id);
        $this->assertNull(Note::sole()->account_id);
        Event::assertNotDispatched(GuestTransferred::class);
    }

    public function test_reporting_a_failure_keeps_guest_data_out_of_logs(): void
    {
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->using(fn () => throw new RuntimeException(self::GUEST)));
        CartItem::create(['guest_id' => self::GUEST]);

        $failure = $this->transferFailure($user);

        $this->assertSame("Could not transfer a guest to user [{$user->id}].", $failure->getMessage());
        $this->assertSame(self::GUEST, $failure->guest->id);
        $this->assertSame(['user_id' => $user->id], $failure->context());

        Event::fake([MessageLogged::class]);
        report($failure);
        Event::assertDispatched(MessageLogged::class, fn (MessageLogged $log) => $log->message === $failure->getMessage()
            && $log->context === ['user_id' => $user->id, 'cause' => RuntimeException::class]);
    }

    #[DefineEnvironment('withoutTransactions')]
    public function test_without_transactions_a_failure_keeps_what_was_already_transferred(): void
    {
        $user = $this->user();
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->using(fn () => throw new RuntimeException('Boom')));
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        Profile::create(['guest_id' => self::GUEST]);

        $this->transferFailure($user);

        $this->assertSame($user->id, Draft::sole()->user_id);
    }

    public function test_a_failed_transfer_releases_its_locks(): void
    {
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->using(fn () => throw new RuntimeException('Boom')));
        CartItem::create(['guest_id' => self::GUEST]);

        $this->transferFailure($user);

        $this->assertTrue($this->lockIsFree(self::guestLockKey()));
        $this->assertTrue($this->lockIsFree("user:{$user->id}"));
    }

    public function test_a_later_transfer_takes_the_locks_again(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $user = $this->user();
        $this->transfer($user);
        Cache::lock('morpheus:'.self::guestLockKey(), 60)->get();

        $this->assertInstanceOf(LockTimeoutException::class, $this->transferFailure($user)->getPrevious());
    }

    /**
     * @return iterable<string, array{Closure(User): string}>
     */
    public static function lockedOwners(): iterable
    {
        yield 'the guest' => [fn () => self::guestLockKey()];
        yield 'the user' => [fn (User $user) => "user:{$user->id}"];
    }

    /**
     * @param  Closure(User): string  $owner
     */
    #[DataProvider('lockedOwners')]
    public function test_a_transfer_fails_when_its_guest_or_user_stays_locked(Closure $owner): void
    {
        Sleep::fake(syncWithCarbon: true);
        $user = $this->user();
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        Cache::lock('morpheus:'.$owner($user), 60)->get();

        $failure = $this->transferFailure($user);

        $this->assertInstanceOf(LockTimeoutException::class, $failure->getPrevious());
        $this->assertNull(Draft::sole()->user_id);
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function lockWaits(): iterable
    {
        yield 'released within the wait' => [2, true];
        yield 'held past the wait' => [4, false];
    }

    #[DataProvider('lockWaits')]
    public function test_a_transfer_waits_lock_wait_seconds_for_a_lock(int $heldFor, bool $transfers): void
    {
        Sleep::fake(syncWithCarbon: true);
        config(['morpheus.lock_wait_seconds' => 3]);
        $user = $this->user();
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        Cache::lock('morpheus:'.self::guestLockKey(), $heldFor)->get();

        rescue(fn () => $this->transfer($user), report: false);

        $this->assertSame($transfers, Draft::sole()->user_id === $user->id);
    }

    public function test_locks_live_in_the_configured_store(): void
    {
        Sleep::fake(syncWithCarbon: true);
        config(['cache.stores.locks' => ['driver' => 'array'], 'morpheus.lock_store' => 'locks']);
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        Cache::store('locks')->lock('morpheus:'.self::guestLockKey(), 60)->get();

        $this->assertInstanceOf(LockTimeoutException::class, $this->transferFailure($this->user())->getPrevious());
    }

    public function test_a_store_that_cant_hold_locks_is_refused(): void
    {
        config(['cache.stores.apc' => ['driver' => 'apc'], 'morpheus.lock_store' => 'apc']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The [apc] cache store can't hold locks; set morpheus.lock_store to one that can.");

        $this->transfer($this->user());
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function invalidLockTimes(): iterable
    {
        yield 'no lock seconds' => [['morpheus.lock_seconds' => 0]];
        yield 'a negative wait' => [['morpheus.lock_wait_seconds' => -1]];
    }

    /**
     * @param  array<string, int>  $config
     */
    #[DataProvider('invalidLockTimes')]
    public function test_lock_times_are_validated(array $config): void
    {
        config($config);

        $this->expectException(InvalidArgumentException::class);

        $this->transfer($this->user());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lockStores(): iterable
    {
        yield 'array' => ['array'];
        yield 'database' => ['database'];
    }

    #[DataProvider('lockStores')]
    public function test_a_transfer_that_outlives_its_lock_writes_nothing_and_fails(string $store): void
    {
        config(['morpheus.lock_store' => $store, 'morpheus.lock_seconds' => 30]);
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->using(function ($records) use ($store, $user) {
            $records->update(['user_id' => $user->id]);
            $this->travel(31)->seconds();
            Cache::store($store)->lock('morpheus:'.self::guestLockKey(), 60)->get();
        }));
        CartItem::create(['guest_id' => self::GUEST]);

        $failure = $this->transferFailure($user);

        $this->assertInstanceOf(LockExpired::class, $failure->getPrevious());
        $this->assertNull(CartItem::sole()->user_id);
    }

    #[DataProvider('lockStores')]
    public function test_inside_the_apps_transaction_a_lock_lost_before_the_commit_is_reported(string $store): void
    {
        Exceptions::fake();
        config(['morpheus.lock_store' => $store]);
        $user = $this->user();
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        DB::transaction(function () use ($store, $user) {
            $this->transfer($user);
            $this->travel(61)->seconds();
            Cache::store($store)->lock('morpheus:'.self::guestLockKey(), 60)->get();
        });

        Exceptions::assertReported(LockExpired::class);
        $this->assertFalse(Cache::store($store)->lock('morpheus:'.self::guestLockKey())->get(), "The other process's lock was released.");
    }

    public function test_inside_the_apps_transaction_the_locks_are_held_until_it_commits(): void
    {
        $user = $this->user();

        DB::transaction(function () use ($user) {
            $this->transfer($user);

            $this->assertFalse($this->lockIsFree(self::guestLockKey()));
        });

        $this->assertTrue($this->lockIsFree(self::guestLockKey()));
        $this->assertTrue($this->lockIsFree("user:{$user->id}"));
    }

    public function test_inside_the_apps_transaction_the_locks_are_released_on_rollback(): void
    {
        $user = $this->user();

        rescue(fn () => DB::transaction(function () use ($user) {
            $this->transfer($user);

            throw new RuntimeException('Registration failed');
        }), report: false);

        $this->assertTrue($this->lockIsFree(self::guestLockKey()));
        $this->assertTrue($this->lockIsFree("user:{$user->id}"));
    }

    public function test_the_locks_are_released_when_an_outer_transaction_rolls_back_after_a_nested_one_committed(): void
    {
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        rescue(fn () => DB::transaction(function () use ($user) {
            DB::transaction(fn () => $this->transfer($user));

            throw new RuntimeException('Payment declined.');
        }), report: false);

        $this->assertNull(CartItem::sole()->user_id);
        $this->assertTrue($this->lockIsFree(self::guestLockKey()));
    }

    public function test_a_transaction_on_another_connection_does_not_end_the_locks(): void
    {
        $user = $this->user();

        DB::transaction(function () use ($user) {
            DB::connection('second')->transaction(fn () => $this->transfer($user));

            $this->assertFalse($this->lockIsFree(self::guestLockKey()));
        });
    }

    public function test_the_current_guest_can_be_transferred_twice_in_one_transaction(): void
    {
        $user = $this->user();
        $this->visitAsGuest(Guest::from(self::GUEST));
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        $second = DB::transaction(function () use ($user) {
            Morpheus::guest()?->transferTo($user);

            return Morpheus::guest()?->transferTo($user);
        });

        $this->assertTrue($second?->isEmpty());
    }

    #[DefineEnvironment('withoutTransactions')]
    public function test_a_lock_that_expired_before_a_later_transfer_in_the_same_transaction_stops_it_writing(): void
    {
        $user = $this->user();

        $failure = DB::transaction(function () use ($user) {
            $this->transfer($user);
            $this->travel(61)->seconds();
            Cache::lock('morpheus:'.self::guestLockKey(), 60)->get();
            Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

            return $this->transferFailure($user);
        });

        $this->assertInstanceOf(LockExpired::class, $failure->getPrevious());
        $this->assertNull(Draft::sole()->user_id);
    }

    public function test_guest_transferred_waits_for_the_apps_transaction(): void
    {
        $dispatched = false;
        Event::listen(GuestTransferred::class, function () use (&$dispatched) {
            $dispatched = true;
        });
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        DB::transaction(function () use (&$dispatched) {
            $this->transfer($this->user());

            $this->assertFalse($dispatched);
        });

        $this->assertTrue($dispatched);
    }

    public function test_guest_transferred_waits_for_every_connection_the_transfer_wrote_to(): void
    {
        Event::fake([GuestTransferred::class]);
        $user = $this->user();
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        rescue(fn () => DB::transaction(function () use ($user) {
            DB::connection('second')->transaction(fn () => $this->transfer($user));

            throw new RuntimeException('Rolled back.');
        }), report: false);

        $this->assertNull(Draft::sole()->user_id);
        Event::assertNotDispatched(GuestTransferred::class);
    }

    public function test_a_transfer_by_hand_in_a_rolled_back_transaction_keeps_the_current_guest(): void
    {
        $user = $this->user();
        $this->visitAsGuest(Guest::from(self::GUEST));
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        rescue(fn () => DB::transaction(function () use ($user) {
            Morpheus::guest()?->transferTo($user);

            throw new RuntimeException('Registration failed');
        }), report: false);

        $this->assertSame(self::GUEST, Morpheus::guest()?->id);
    }

    public function test_a_transfer_by_hand_in_a_rolled_back_nested_transaction_keeps_the_current_guest(): void
    {
        $user = $this->user();
        $this->visitAsGuest(Guest::from(self::GUEST));
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        rescue(fn () => DB::transaction(function () use ($user) {
            DB::transaction(fn () => Morpheus::guest()?->transferTo($user));

            throw new RuntimeException('Payment declined.');
        }), report: false);

        $this->assertNull(Draft::sole()->user_id);
        $this->assertSame(self::GUEST, Morpheus::guest()?->id);
    }

    public function test_a_preview_runs_while_the_guest_is_locked(): void
    {
        Sleep::fake(syncWithCarbon: true);
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        Cache::lock('morpheus:'.self::guestLockKey(), 60)->get();

        $this->assertSame(1, Guest::from(self::GUEST)->previewTransferTo($this->user())->moved());
    }

    protected function withoutTransactions($app): void
    {
        $app['config']->set('morpheus.transactions', false);
    }

    private static function guestLockKey(): string
    {
        return 'guest:'.hash('sha256', self::GUEST);
    }

    private function lockIsFree(string $key): bool
    {
        $lock = Cache::lock("morpheus:{$key}");

        return $lock->get() && $lock->release();
    }
}
