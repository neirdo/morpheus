<?php

namespace Morpheus\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\Fixtures\Draft;
use Morpheus\Tests\TestCase;
use Morpheus\TransferRules;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class TransferCommandTest extends TestCase
{
    private const array COLUMNS = ['Model', 'Moved', 'Merged', 'Handled'];

    public function test_it_transfers_a_guest_to_a_user(): void
    {
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->using(fn () => null));
        CartItem::create(['guest_id' => self::GUEST]);
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        $this->artisan('morpheus:transfer', ['guest' => self::GUEST, 'user' => $user->id])
            ->expectsTable(self::COLUMNS, [[CartItem::class, 0, 0, 1], [Draft::class, 1, 0, 0]])
            ->doesntExpectOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertSame($user->id, Draft::sole()->user_id);
    }

    public function test_dry_run_previews_the_counts_and_writes_nothing(): void
    {
        $user = $this->user();
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        $this->artisan('morpheus:transfer', ['guest' => self::GUEST, 'user' => $user->id, '--dry-run' => true])
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->expectsTable(self::COLUMNS, [[Draft::class, 1, 0, 0]])
            ->assertSuccessful();

        $this->assertNull(Draft::sole()->user_id);
    }

    public function test_it_says_when_there_is_nothing_to_transfer(): void
    {
        $this->artisan('morpheus:transfer', ['guest' => self::GUEST, 'user' => $this->user()->id])
            ->expectsOutputToContain('nothing to transfer')
            ->assertSuccessful();
    }

    public function test_the_guest_id_is_trimmed_and_lower_cased(): void
    {
        $user = $this->user();
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        $this->artisan('morpheus:transfer', ['guest' => ' '.strtoupper(self::GUEST).' ', 'user' => $user->id])->assertSuccessful();

        $this->assertSame($user->id, Draft::sole()->user_id);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidGuestIds(): iterable
    {
        yield 'empty' => [''];
        yield 'not a UUID' => ['guest-1'];
    }

    #[DataProvider('invalidGuestIds')]
    public function test_the_guest_id_must_be_a_uuid(string $guest): void
    {
        $this->artisan('morpheus:transfer', ['guest' => $guest, 'user' => $this->user()->id])
            ->expectsOutputToContain('The guest ID must be a UUID.')
            ->assertFailed();
    }

    public function test_a_failed_transfer_omits_sensitive_cause_details(): void
    {
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->using(fn () => throw new RuntimeException(self::GUEST)));
        CartItem::create(['guest_id' => self::GUEST]);

        $this->artisan('morpheus:transfer', ['guest' => self::GUEST, 'user' => $this->user()->id])
            ->expectsOutputToContain('Could not transfer a guest to user')
            ->doesntExpectOutputToContain(self::GUEST)
            ->assertFailed();
    }

    public function test_a_locked_guest_asks_to_try_again(): void
    {
        Sleep::fake(syncWithCarbon: true);
        Cache::lock('morpheus:guest:'.hash('sha256', self::GUEST), 60)->get();

        $this->artisan('morpheus:transfer', ['guest' => self::GUEST, 'user' => $this->user()->id])
            ->expectsOutputToContain('Another transfer of this guest or user is running; try again.')
            ->assertFailed();
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function guardChoices(): iterable
    {
        yield 'the first defined guard' => [[], 'User [1] not found for guard [customer].'];
        yield 'the given guard' => [['--guard' => 'web'], 'Draft'];
    }

    /**
     * @param  array<string, string>  $options
     */
    #[DataProvider('guardChoices')]
    public function test_users_are_found_through_the_first_defined_guard_or_the_given_one(array $options, string $output): void
    {
        config([
            'auth.guards.customer' => ['driver' => 'session', 'provider' => 'customers'],
            'auth.providers.customers' => ['driver' => 'database', 'table' => 'customers'],
            'morpheus.guards' => ['undefined', 'customer', 'web'],
        ]);
        Schema::create('customers', fn (Blueprint $table) => $table->id());
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        $this->artisan('morpheus:transfer', ['guest' => self::GUEST, 'user' => $this->user()->id, ...$options])
            ->expectsOutputToContain($output);
    }

    public function test_a_guard_without_a_provider_finds_users_through_the_default_guards_provider(): void
    {
        config([
            'auth.guards.sanctum.provider' => null,
            'auth.guards.web.provider' => 'members',
            'auth.providers.members' => config('auth.providers.users'),
            'auth.providers.users' => null,
        ]);

        $this->artisan('morpheus:transfer', ['guest' => self::GUEST, 'user' => $this->user()->id, '--guard' => 'sanctum'])
            ->assertSuccessful();
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>, string}>
     */
    public static function unusableGuards(): iterable
    {
        yield 'given' => [['--guard' => 'sanctum'], ['web'], "Guard [sanctum] isn't in morpheus.guards, or the app doesn't define it."];
        yield 'configured' => [[], ['nope'], 'No --guard given, and the app defines none of morpheus.guards.'];
    }

    /**
     * @param  array<string, string>  $options
     * @param  list<string>  $guards
     */
    #[DataProvider('unusableGuards')]
    public function test_it_only_uses_defined_guards_from_morpheus_guards(array $options, array $guards, string $error): void
    {
        config(['morpheus.guards' => $guards]);

        $this->artisan('morpheus:transfer', ['guest' => self::GUEST, 'user' => $this->user()->id, ...$options])
            ->expectsOutputToContain($error)
            ->assertFailed();
    }
}
