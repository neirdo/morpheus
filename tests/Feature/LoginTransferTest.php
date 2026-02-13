<?php

namespace Morpheus\Tests\Feature;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Morpheus\Events\GuestTransferred;
use Morpheus\Exceptions\TransferFailed;
use Morpheus\Facades\Morpheus;
use Morpheus\Guest;
use Morpheus\Http\Middleware\IdentifyGuest;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\Fixtures\InTransaction;
use Morpheus\Tests\Fixtures\Note;
use Morpheus\Tests\Fixtures\RollBackOnServerError;
use Morpheus\Tests\Fixtures\User;
use Morpheus\Tests\TestCase;
use Morpheus\TransferRules;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class LoginTransferTest extends TestCase
{
    public function test_a_session_login_transfers_and_forgets_the_guest(): void
    {
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->post("login/{$user->id}")
            ->assertCookieExpired(self::COOKIE)
            ->assertHeaderMissing(self::HEADER);

        $this->assertSame($user->id, CartItem::sole()->user_id);
    }

    public function test_a_token_login_transfers_before_the_route_runs(): void
    {
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 4]);

        $this->getJson('api/cart', ['Authorization' => "Bearer {$user->id}", self::HEADER => $this->headerToken()])
            ->assertExactJson([4])
            ->assertHeader(self::HEADER, '');

        $this->assertSame($user->id, CartItem::sole()->user_id);
    }

    public function test_a_token_login_leaves_alone_a_cookie_that_holds_another_guest(): void
    {
        $user = $this->user();
        CartItem::create(['guest_id' => self::OTHER_GUEST]);

        $this->withCredentials()
            ->withUnencryptedCookie(self::COOKIE, $this->cookieToken(self::OTHER_GUEST))
            ->getJson('api/guest', ['Authorization' => "Bearer {$user->id}", self::HEADER => $this->headerToken()])
            ->assertHeader(self::HEADER, '')
            ->assertCookieMissing(self::COOKIE);

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_identify_guest_in_both_the_global_stack_and_a_group_transfers_a_token_login_once(): void
    {
        Event::fake([GuestTransferred::class]);
        $this->app->make(Kernel::class)->pushMiddleware(IdentifyGuest::class);
        $user = $this->user();

        $this->getJson('api/guest', ['Authorization' => "Bearer {$user->id}", self::HEADER => $this->headerToken()])->assertOk();

        Event::assertDispatchedTimes(GuestTransferred::class, 1);
    }

    public function test_acting_as_a_token_guard_user_transfers_on_the_next_request_that_sends_the_guest_id(): void
    {
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->actingAs($user, 'sanctum')->getJson('api/guest', [self::HEADER => $this->headerToken()])->assertHeader(self::HEADER, '');

        $this->assertSame($user->id, CartItem::sole()->user_id);
    }

    public function test_a_session_user_seen_through_a_token_guard_is_not_a_token_login(): void
    {
        // Sanctum's guard returns the session user for requests from the app's own front end.
        Auth::viaRequest('spa', fn (Request $request) => Auth::guard('web')->user());
        config(['auth.guards.spa' => ['driver' => 'spa'], 'morpheus.guards' => ['spa']]);
        CartItem::create(['guest_id' => self::GUEST]);

        $this->actingAs($this->user(), 'web')->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('guest')->assertOk();

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_logins_on_guards_outside_the_list_are_ignored(): void
    {
        config(['morpheus.guards' => ['admin']]);
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->post("login/{$this->user()->id}")
            ->tap($this->assertGuestCookie(...));

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_token_guards_outside_the_list_are_ignored(): void
    {
        config(['morpheus.guards' => ['web']]);
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->getJson('api/me', ['Authorization' => "Bearer {$user->id}", self::HEADER => $this->headerToken()])
            ->tap($this->assertGuestHeader(...));

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_nothing_transfers_with_auto_transfer_off(): void
    {
        config(['morpheus.auto_transfer' => false]);
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->post("login/{$this->user()->id}")
            ->tap($this->assertGuestCookie(...));

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_a_failed_transfer_is_reported_and_keeps_the_guest_without_blocking_the_login(): void
    {
        Exceptions::fake();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->using(fn () => throw new RuntimeException('Boom')));
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->post("login/{$this->user()->id}")
            ->assertOk()
            ->tap($this->assertGuestCookie(...));

        Exceptions::assertReported(TransferFailed::class);
        $this->assertAuthenticated();
        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_misconfigured_rules_fail_the_login(): void
    {
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('user_id'));
        $this->visitAsGuest(Guest::from(self::GUEST));

        $this->expectException(InvalidArgumentException::class);

        Auth::login($this->user());
    }

    public function test_a_user_set_without_logging_in_takes_nothing_from_the_guest(): void
    {
        CartItem::create(['guest_id' => self::GUEST]);

        $this->actingAs($this->user())->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('guest')->assertOk();

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_a_user_set_on_a_custom_stateful_guard_takes_nothing_from_the_guest(): void
    {
        Auth::extend('custom-session', fn (Application $app, string $name, array $config) => new SessionGuard(
            $name, Auth::createUserProvider($config['provider']), $app['session.store'],
        ));
        config(['auth.guards.shop' => ['driver' => 'custom-session', 'provider' => 'users'], 'morpheus.guards' => ['shop']]);
        CartItem::create(['guest_id' => self::GUEST]);

        $this->actingAs($this->user(), 'shop')->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('guest')->assertOk();

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_a_login_whose_request_carries_no_guest_transfers_the_guest_the_next_request_sends(): void
    {
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);
        $login = $this->post("login/{$user->id}");
        Auth::forgetGuards();

        $this->withSessionOf($login)
            ->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->get('guest')
            ->assertCookieExpired(self::COOKIE);

        $this->assertSame($user->id, CartItem::sole()->user_id);
    }

    public function test_a_pending_login_waits_through_requests_that_send_no_guest_id(): void
    {
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);
        $login = $this->post("login/{$user->id}");
        Auth::forgetGuards();

        // The redirect after a login from another site, still without the same-site=strict cookie.
        $this->withSessionOf($login)->get('guest');
        Auth::forgetGuards();

        $this->withSessionOf($login)->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('guest');

        $this->assertSame($user->id, CartItem::sole()->user_id);
    }

    public function test_a_pending_login_transfers_only_the_first_guest_sent_after_it(): void
    {
        CartItem::create(['guest_id' => self::OTHER_GUEST]);
        $login = $this->post("login/{$this->user()->id}");
        Auth::forgetGuards();

        $this->withSessionOf($login)->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('guest');
        Auth::forgetGuards();
        $this->withSessionOf($login)->withUnencryptedCookie(self::COOKIE, $this->cookieToken(self::OTHER_GUEST))->get('guest');

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_a_pending_login_whose_transfer_rolls_back_is_finished_by_the_next_request(): void
    {
        $this->app->make(Kernel::class)->pushMiddleware(RollBackOnServerError::class);
        Route::middleware('web')->get('broken', fn () => throw new RuntimeException('Mail server down.'));
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);
        $login = $this->post("login/{$user->id}");
        Auth::forgetGuards();

        $this->withSessionOf($login)
            ->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->get('broken')
            ->assertServerError()
            ->tap($this->assertGuestCookie(...));
        $this->assertNull(CartItem::sole()->user_id);
        Auth::forgetGuards();

        $this->withSessionOf($login)->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('guest');

        $this->assertSame($user->id, CartItem::sole()->user_id);
    }

    public function test_a_login_that_carried_no_guest_gives_nothing_to_another_user_logged_in_since(): void
    {
        $login = $this->post("login/{$this->user()->id}");
        Auth::forgetGuards();
        $other = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withSessionOf($login)->actingAs($other)->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('guest');

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_a_login_in_a_rolled_back_transaction_leaves_the_guest_and_its_records_on_every_connection(): void
    {
        $user = $this->user();
        $this->visitAsGuest(Guest::from(self::GUEST));
        Note::create(['visitor_id' => self::GUEST, 'body' => 'a']);

        rescue(fn () => DB::transaction(function () use ($user) {
            Auth::login($user);

            throw new RuntimeException('Registration failed');
        }), report: false);

        $this->assertNull(Note::sole()->account_id);
        $this->assertSame(self::GUEST, Morpheus::guest()?->id);
    }

    public function test_a_login_in_a_rolled_back_transaction_on_another_connection_transfers_nothing(): void
    {
        $user = $this->user();
        $this->visitAsGuest(Guest::from(self::GUEST));
        CartItem::create(['guest_id' => self::GUEST]);

        rescue(fn () => DB::connection('second')->transaction(function () use ($user) {
            Auth::login($user);

            throw new RuntimeException('Registration failed');
        }), report: false);

        $this->assertNull(CartItem::sole()->user_id);
        $this->assertSame(self::GUEST, Morpheus::guest()?->id);
    }

    public function test_a_login_in_a_rolled_back_nested_transaction_keeps_the_guest(): void
    {
        Route::middleware('web')->post('register/{user}', function (User $user) {
            rescue(fn () => DB::transaction(function () use ($user) {
                DB::transaction(fn () => Auth::login($user));

                throw new RuntimeException('Payment declined.');
            }), report: false);
        });
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->post("register/{$user->id}")
            ->tap($this->assertGuestCookie(...));

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_a_login_in_a_transaction_transfers_once_it_commits(): void
    {
        $user = $this->user();
        $this->visitAsGuest(Guest::from(self::GUEST));
        Note::create(['visitor_id' => self::GUEST, 'body' => 'a']);

        DB::transaction(function () use ($user) {
            Auth::login($user);

            $this->assertNull(Note::sole()->account_id);
        });

        $this->assertSame($user->id, Note::sole()->account_id);
    }

    public function test_a_login_in_a_transaction_around_the_middleware_transfers_on_commit_and_the_next_request_forgets_the_guest(): void
    {
        $this->app->make(Kernel::class)->pushMiddleware(InTransaction::class);
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $login = $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->post("login/{$user->id}")
            ->tap($this->assertGuestCookie(...));

        $this->assertSame($user->id, CartItem::sole()->user_id);
        $this->withSessionOf($login)
            ->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->get('guest')
            ->assertCookieExpired(self::COOKIE);
    }

    public function test_a_login_rolled_back_after_the_response_was_made_keeps_the_guest(): void
    {
        $this->app->make(Kernel::class)->pushMiddleware(RollBackOnServerError::class);
        Route::middleware('web')->post('register/{user}', function (User $user) {
            Auth::login($user);

            throw new RuntimeException('Mail server down.');
        });
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->post("register/{$user->id}")
            ->assertServerError()
            ->tap($this->assertGuestCookie(...));

        $this->assertNull(CartItem::sole()->user_id);
    }

    public function test_a_transfer_by_hand_inside_a_transaction_around_the_middleware_keeps_the_guest_until_it_commits(): void
    {
        Event::fake([GuestTransferred::class]);
        config(['morpheus.auto_transfer' => false]);
        $this->app->make(Kernel::class)->pushMiddleware(InTransaction::class);
        Route::middleware('web')->post('claim/{user}', fn (User $user) => Morpheus::guest()?->transferTo($user)->moved());
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->post("claim/{$user->id}")
            ->tap($this->assertGuestCookie(...));

        $this->assertSame($user->id, CartItem::sole()->user_id);
        Event::assertDispatchedTimes(GuestTransferred::class, 1);
    }

    public function test_a_guest_who_claims_their_records_and_keeps_shopping_gets_a_new_guest_id(): void
    {
        config(['morpheus.auto_transfer' => false]);
        Route::middleware('web')->post('claim/{user}', function (User $user) {
            Morpheus::guest()?->transferTo($user);

            return CartItem::create(['product_id' => 2]);
        });
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 1]);

        $response = $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->post("claim/{$this->user()->id}");

        $newGuest = CartItem::where('product_id', 2)->sole()->guest_id;
        $this->assertNotSame(self::GUEST, $newGuest);
        $this->assertGuestCookie($response, $newGuest);
    }

    public function test_records_a_guest_creates_after_its_transfer_in_a_transaction_go_to_the_same_user(): void
    {
        Event::fake([GuestTransferred::class]);
        config(['morpheus.auto_transfer' => false]);
        Route::middleware('web')->post('claim/{user}', fn (User $user) => DB::transaction(function () use ($user) {
            Morpheus::guest()?->transferTo($user);

            return CartItem::create(['product_id' => 2]);
        }));
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 1]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->post("claim/{$user->id}")
            ->assertCookieExpired(self::COOKIE);

        $this->assertSame([$user->id, $user->id], CartItem::pluck('user_id')->all());
        Event::assertDispatchedTimes(GuestTransferred::class, 2);
    }

    public function test_records_created_after_a_transfer_in_a_transaction_that_fail_to_transfer_keep_the_guest(): void
    {
        Exceptions::fake();
        config(['morpheus.auto_transfer' => false]);
        $this->rules(Note::class, fn (TransferRules $rules) => $rules->using(fn () => throw new RuntimeException('Boom')));
        Route::middleware('web')->post('claim/{user}', fn (User $user) => DB::transaction(function () use ($user) {
            Morpheus::guest()?->transferTo($user);

            return Note::create(['body' => 'a']);
        }));
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->post("claim/{$this->user()->id}")
            ->assertCreated()
            ->tap($this->assertGuestCookie(...));

        Exceptions::assertReported(TransferFailed::class);
        $this->assertSame(self::GUEST, Note::sole()->visitor_id);
    }

    public function test_a_remember_me_login_on_an_authenticated_route_transfers(): void
    {
        Route::middleware(['web', 'auth'])->get('account', fn () => 'ok');
        $user = $this->user();
        $user->forceFill(['password' => 'hash', 'remember_token' => 'token'])->save();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->withCookie(Auth::guard('web')->getRecallerName(), "{$user->id}|token|hash")
            ->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->get('account')
            ->assertOk();

        $this->assertSame($user->id, CartItem::sole()->user_id);
    }

    /**
     * The test client keeps no cookies between requests.
     *
     * @param  TestResponse<Response>  $response
     */
    private function withSessionOf(TestResponse $response): static
    {
        $name = config('session.cookie');

        return $this->withCookie($name, (string) $response->getCookie($name)?->getValue());
    }
}
