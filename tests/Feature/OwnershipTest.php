<?php

namespace Morpheus\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Morpheus\Facades\Morpheus;
use Morpheus\Guest;
use Morpheus\Http\Middleware\WithoutGuests;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\Fixtures\Note;
use Morpheus\Tests\Fixtures\User;
use Morpheus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class OwnershipTest extends TestCase
{
    public function test_a_logged_in_users_records_get_their_user_id_and_no_guest(): void
    {
        $user = $this->user();

        $this->postJson('api/cart', [], ['Authorization' => "Bearer {$user->id}"])->assertHeaderMissing(self::HEADER);
        $this->actingAs($user)->post('cart', ['product_id' => 2])->assertCookieMissing(self::COOKIE);

        $this->assertSame([[$user->id, null], [$user->id, null]], CartItem::orderBy('id')->get()->map(fn (CartItem $item) => [$item->user_id, $item->guest_id])->all());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function visitors(): iterable
    {
        yield 'a guest' => [false];
        yield 'a user' => [true];
    }

    #[DataProvider('visitors')]
    public function test_owner_columns_set_explicitly_are_not_overwritten(bool $loggedIn): void
    {
        $this->visitAsGuest(Guest::from(self::GUEST));
        $other = $this->user();

        if ($loggedIn) {
            $this->actingAs($this->user());
        }

        $forUser = CartItem::create(['user_id' => $other->id]);
        $forGuest = CartItem::create(['guest_id' => self::OTHER_GUEST]);

        $this->assertSame([$other->id, null], [$forUser->user_id, $forUser->guest_id]);
        $this->assertSame([self::OTHER_GUEST, null], [$forGuest->guest_id, $forGuest->user_id]);
    }

    public function test_records_created_outside_the_middleware_get_no_owner(): void
    {
        $this->assertNull(Morpheus::ensureGuest());
        $this->assertSame([null, null], [CartItem::create()->guest_id, CartItem::create()->user_id]);
    }

    public function test_forgetting_the_guest_outside_the_middleware_starts_no_guest(): void
    {
        Morpheus::forgetGuest();

        $this->assertNull(Morpheus::ensureGuest());
    }

    public function test_guest_id_and_user_id_constants_rename_the_columns_everywhere(): void
    {
        $this->visitAsGuest(Guest::from(self::GUEST));
        $user = $this->user();

        $note = Note::create(['body' => 'a']);

        $this->assertSame(self::GUEST, $note->visitor_id);
        $this->assertArrayNotHasKey('visitor_id', $note->toArray());

        $this->transfer($user);

        $this->assertSame($user->id, $note->fresh()?->account_id);
    }

    public function test_owned_by_current_owner_scopes_to_the_user_or_the_guest(): void
    {
        config(['morpheus.auto_transfer' => false]);
        $user = $this->user();
        CartItem::create(['user_id' => $user->id, 'product_id' => 1]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 2]);
        CartItem::create(['guest_id' => self::GUEST, 'user_id' => $user->id, 'product_id' => 3]);
        CartItem::create(['product_id' => 4]);

        $this->get('cart')->assertExactJson([]);
        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('cart')->assertExactJson([2]);
        $this->actingAs($user)->get('cart')->assertExactJson([1, 3]);
    }

    public function test_route_bindings_see_the_current_guest(): void
    {
        $item = CartItem::create(['guest_id' => self::GUEST]);
        Route::bind('ownedItem', fn (string $id) => CartItem::ownedByCurrentOwner()->findOrFail($id));
        Route::middleware('web')->get('owned/{ownedItem}', fn (CartItem $ownedItem) => $ownedItem->id);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get("owned/{$item->id}")->assertOk();
    }

    public function test_without_guests_no_guest_is_created_or_assigned_and_the_cookie_is_left_alone(): void
    {
        Route::middleware(['web', WithoutGuests::class])->post('admin/cart', fn () => CartItem::create());

        $this->post('admin/cart')->assertCreated()->assertCookieMissing(self::COOKIE);
        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->post('admin/cart')->assertCookieMissing(self::COOKIE);

        $this->assertSame([null, null], CartItem::pluck('guest_id')->all());
    }

    public function test_without_guests_a_logged_in_user_takes_nothing_from_the_guest(): void
    {
        Route::middleware(['web', WithoutGuests::class])->get('admin', fn () => 'ok');
        Route::middleware(['web', WithoutGuests::class])->post('admin/login', fn () => Auth::login(User::findOrFail(request('id'))));
        $admin = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('admin', ['Authorization' => "Bearer {$admin->id}"])->assertCookieMissing(self::COOKIE);
        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->post('admin/login', ['id' => $admin->id]);

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_owned_by_scopes_select_a_users_a_guests_or_any_guests_untransferred_records(): void
    {
        $user = $this->user();
        $mine = CartItem::create(['user_id' => $user->id, 'product_id' => 1]);
        $transferred = CartItem::create(['guest_id' => self::GUEST, 'user_id' => $user->id, 'product_id' => 2]);
        $guests = CartItem::create(['guest_id' => self::GUEST, 'product_id' => 3]);
        $others = CartItem::create(['guest_id' => self::OTHER_GUEST, 'product_id' => 4]);
        CartItem::create(['product_id' => 5]);

        $ids = fn ($query) => $query->orderBy('id')->pluck('id')->all();

        $this->assertSame([$mine->id, $transferred->id], $ids(CartItem::ownedByUser($user)));
        $this->assertSame([$mine->id, $transferred->id], $ids(CartItem::ownedByUser((string) $user->id)));
        $guest = Guest::from(self::GUEST);
        $this->assertSame([$guests->id], $ids(CartItem::ownedByGuest($guest)));
        $this->assertSame([$transferred->id, $guests->id], $ids(CartItem::originatedFromGuest($guest)));
        $this->assertSame([$guests->id, $others->id], $ids(CartItem::ownedByAnyGuest()));
    }

    public function test_deleting_a_guests_notes_preserves_transferred_notes(): void
    {
        $user = $this->user();
        $guest = Guest::from(self::GUEST);
        $claimed = Note::create(['visitor_id' => $guest->id, 'body' => 'claimed']);
        $guest->transferTo($user);
        Note::create(['visitor_id' => $guest->id, 'body' => 'unclaimed']);

        Note::ownedByGuest($guest)->delete();

        $this->assertTrue(Note::sole()->is($claimed));
        $this->assertTrue(Note::originatedFromGuest($guest)->ownedByUser($user)->sole()->is($claimed));
    }

    /**
     * @return iterable<string, array{?string, bool, array<string, mixed>, bool}>
     */
    public static function recordsAndVisitors(): iterable
    {
        yield "a guest's record, no visitor" => [null, false, ['guest_id' => self::GUEST], false];
        yield "a guest's record, the guest" => [self::GUEST, false, ['guest_id' => self::GUEST], true];
        yield 'a transferred record, the guest' => [self::GUEST, false, ['guest_id' => self::GUEST, 'user_id' => 1], false];
        yield "a user's record, the guest" => [self::GUEST, false, ['user_id' => '1'], false];
        yield "a guest's record, the user" => [self::GUEST, true, ['guest_id' => self::GUEST], false];
        yield "a user's record stored as a string, the user" => [self::GUEST, true, ['user_id' => '1'], true];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    #[DataProvider('recordsAndVisitors')]
    public function test_a_record_is_owned_by_the_user_or_else_the_guest(?string $guest, bool $loggedIn, array $record, bool $owned): void
    {
        $user = $this->user();

        if ($guest !== null) {
            $this->visitAsGuest(Guest::from($guest));
        }

        if ($loggedIn) {
            $this->actingAs($user);
        }

        $this->assertSame($owned, (new CartItem($record))->isOwnedByCurrentOwner());
    }

    public function test_forgetting_the_guest_in_a_request_tells_the_client_and_keeps_its_records(): void
    {
        Route::middleware('web')->post('forget', fn () => Morpheus::forgetGuest());
        Route::middleware('api')->post('api/forget', fn () => Morpheus::forgetGuest());
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->post('forget')->assertCookieExpired(self::COOKIE);
        $this->postJson('api/forget', [], [self::HEADER => $this->headerToken()])->assertHeader(self::HEADER, '');

        $this->assertSame(self::GUEST, CartItem::sole()->guest_id);
    }

    public function test_under_without_guests_a_logged_in_admins_records_get_the_admins_user_id(): void
    {
        Route::middleware(['web', WithoutGuests::class])->post('admin/cart', fn () => CartItem::create());
        $admin = $this->user();

        $this->actingAs($admin)->post('admin/cart')->assertCreated();

        $this->assertSame([$admin->id, null], [CartItem::sole()->user_id, CartItem::sole()->guest_id]);
    }

    public function test_blueprint_macros_add_and_drop_the_column(): void
    {
        Schema::create('wishlists', function (Blueprint $table) {
            $table->id();
            $table->guestId();
        });

        $this->assertTrue(Schema::hasIndex('wishlists', ['guest_id']));

        Schema::table('wishlists', fn (Blueprint $table) => $table->dropGuestId());

        $this->assertFalse(Schema::hasColumn('wishlists', 'guest_id'));
    }
}
