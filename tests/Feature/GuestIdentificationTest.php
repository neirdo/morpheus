<?php

namespace Morpheus\Tests\Feature;

use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Morpheus\Contracts\GuestIdentifier;
use Morpheus\Events\GuestCreated;
use Morpheus\Facades\Morpheus;
use Morpheus\Http\Middleware\IdentifyGuest;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\Fixtures\CreateCartItem;
use Morpheus\Tests\Fixtures\DecoratingIdentifier;
use Morpheus\Tests\Fixtures\QueryIdentifier;
use Morpheus\Tests\Fixtures\User;
use Morpheus\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;

use function Illuminate\Support\defer;

class GuestIdentificationTest extends TestCase
{
    public function test_visitors_get_no_guest_until_they_create_something(): void
    {
        $this->get('guest')->assertExactJson(['guest' => null])->assertCookieMissing(self::COOKIE);
    }

    public function test_the_first_records_of_a_request_share_one_new_guest(): void
    {
        Event::fake([GuestCreated::class]);

        $response = $this->post('cart/pair')->assertOk();

        $guestId = CartItem::first()?->guest_id;
        $this->assertSame([$guestId], CartItem::distinct()->pluck('guest_id')->all());
        $this->assertTrue(Str::isUuid($guestId));
        $this->assertGuestCookie($response, $guestId);
        Event::assertDispatchedTimes(GuestCreated::class, 1);
        Event::assertDispatched(GuestCreated::class, fn (GuestCreated $event) => $event->guest->id === $guestId);
    }

    public function test_the_guest_cookie_is_http_only_and_lives_cookie_lifetime_minutes_after_each_request(): void
    {
        $this->freezeSecond();
        config(['morpheus.cookie_lifetime' => '60']);

        $response = $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('guest');
        $cookie = $response->getCookie(self::COOKIE, decrypt: false);

        $this->assertGuestCookie($response);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame(now()->addHour()->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_a_client_that_sends_the_header_empty_gets_its_new_guest_in_the_header_only(): void
    {
        $response = $this->postJson('api/cart', headers: [self::HEADER => ''])->assertCreated();

        $this->assertGuestHeader($response, CartItem::sole()->guest_id);
        $response->assertCookieMissing(self::COOKIE);
    }

    public function test_tokens_and_forget_responses_are_private_and_uncacheable(): void
    {
        Route::middleware('web')->get('cacheable', function () {
            Morpheus::ensureGuest();

            return response('cart')->header('Cache-Control', 'public, s-maxage=60, no-transform');
        });

        $issued = $this->get('cacheable');
        $this->assertTrue($issued->headers->hasCacheControlDirective('no-transform'));
        $this->assertFalse($issued->headers->hasCacheControlDirective('s-maxage'));

        $header = $this->postJson('api/cart', headers: [self::HEADER => '']);
        $forgotten = $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->post("login/{$this->user()->id}");

        foreach ([$issued, $header, $forgotten] as $response) {
            $this->assertTrue($response->headers->hasCacheControlDirective('private'));
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $this->assertFalse($response->headers->hasCacheControlDirective('public'));
        }
    }

    public function test_a_browser_never_gets_the_guest_id_in_a_header(): void
    {
        $this->post('cart')->assertPlainCookie(self::COOKIE)->assertHeaderMissing(self::HEADER);

        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('guest')->assertPlainCookie(self::COOKIE)->assertHeaderMissing(self::HEADER);
    }

    public function test_the_guest_id_is_never_serialized(): void
    {
        $this->post('cart')->assertJsonMissingPath('guest_id')->assertJsonPath('product_id', 1);
    }

    public function test_a_returning_guest_is_recognized_by_the_cookie(): void
    {
        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->post('cart', ['product_id' => 7]);

        $this->assertSame(self::GUEST, CartItem::sole()->guest_id);
        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('cart')->assertExactJson([7]);
    }

    public function test_a_returning_guest_is_recognized_by_the_header_and_sent_back_without_a_cookie(): void
    {
        $this->postJson('api/cart', ['product_id' => 3], [self::HEADER => $this->headerToken()])
            ->tap($this->assertGuestHeader(...))
            ->assertCookieMissing(self::COOKIE);

        $this->getJson('api/cart', [self::HEADER => $this->headerToken()])->assertExactJson([3]);
    }

    public function test_the_header_wins_over_the_cookie(): void
    {
        $this->withCredentials()
            ->withUnencryptedCookie(self::COOKIE, $this->cookieToken(self::OTHER_GUEST))
            ->getJson('api/guest', [self::HEADER => $this->headerToken()])
            ->assertExactJson(['guest' => self::GUEST]);
    }

    public function test_a_guest_id_alone_is_not_a_credential(): void
    {
        $this->withUnencryptedCookie(self::COOKIE, self::GUEST)
            ->get('guest', [self::HEADER => self::GUEST])
            ->assertExactJson(['guest' => null]);
    }

    public function test_transports_reject_each_others_tokens(): void
    {
        $this->withUnencryptedCookie(self::COOKIE, $this->headerToken())
            ->get('guest', [self::HEADER => $this->cookieToken()])
            ->assertExactJson(['guest' => null]);
    }

    public function test_a_renewed_token_survives_the_original_tokens_expiry(): void
    {
        config(['morpheus.token_lifetime' => 10]);
        $this->freezeSecond();
        $first = $this->postJson('api/cart', headers: [self::HEADER => ''])->headers->get(self::HEADER);
        $this->travel(9)->minutes();
        $next = $this->getJson('api/cart', [self::HEADER => $first])->assertExactJson([1])->headers->get(self::HEADER);

        $this->travel(1)->minute();
        $this->getJson('api/cart', [self::HEADER => $first])->assertExactJson([])->assertHeaderMissing(self::HEADER);
        $this->getJson('api/cart', [self::HEADER => $next])->assertExactJson([1]);
    }

    public function test_malformed_tokens_are_ignored(): void
    {
        $this->withUnencryptedCookie(self::COOKIE, 'not-a-uuid')
            ->get('guest', [self::HEADER => 'nope'])
            ->assertExactJson(['guest' => null])
            ->assertCookieMissing(self::COOKIE)
            ->assertHeaderMissing(self::HEADER);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableHeaders(): iterable
    {
        yield 'empty' => [''];
        yield 'malformed' => ['nope'];
    }

    #[DataProvider('unusableHeaders')]
    public function test_an_unusable_header_falls_back_to_a_valid_cookie(string $header): void
    {
        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())
            ->get('guest', [self::HEADER => $header])
            ->tap($this->assertGuestCookie(...))
            ->assertHeaderMissing(self::HEADER)
            ->assertExactJson(['guest' => self::GUEST]);
    }

    #[DefineEnvironment('useSessionCookieSettings')]
    public function test_the_guest_cookie_is_set_and_forgotten_with_the_session_cookie_settings(): void
    {
        $set = $this->post('cart')->getCookie(self::COOKIE, decrypt: false);
        $forgotten = $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->post("login/{$this->user()->id}")->getCookie(self::COOKIE, decrypt: false);

        $this->assertTrue($forgotten?->isCleared());

        foreach ([$set, $forgotten] as $cookie) {
            $this->assertSame(['/shop', '.example.com', true, 'none', true], [
                $cookie?->getPath(), $cookie?->getDomain(), $cookie?->isSecure(), $cookie?->getSameSite(), $cookie?->isPartitioned(),
            ]);
        }
    }

    public function test_a_guest_created_while_a_response_streams_is_refused(): void
    {
        Exceptions::fake();
        Route::middleware('web')->post('chat', fn () => response()->stream(fn () => rescue(fn () => CartItem::create())));

        $this->serve(Request::create('chat', 'POST'));

        Exceptions::assertReported(fn (LogicException $e) => str_contains($e->getMessage(), 'Call Morpheus::ensureGuest() before returning a streamed response.'));
        $this->assertSame(0, CartItem::count());
    }

    public function test_a_returning_guest_keeps_working_while_a_response_streams(): void
    {
        Route::middleware('web')->post('chat', fn () => response()->stream(fn () => CartItem::create()));

        $this->serve(Request::create('chat', 'POST', cookies: [self::COOKIE => $this->cookieToken()]));

        $this->assertSame(self::GUEST, CartItem::sole()->guest_id);
    }

    /**
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function afterTheResponse(): iterable
    {
        yield 'defer()' => [fn () => defer(fn () => rescue(fn () => CartItem::create()))];
        yield 'an after-response job' => [fn () => CreateCartItem::dispatchAfterResponse()];
    }

    /**
     * @param  Closure(): mixed  $schedule
     */
    #[DataProvider('afterTheResponse')]
    public function test_a_guest_created_after_the_response_is_refused(Closure $schedule): void
    {
        Exceptions::fake();
        Route::middleware('web')->post('later', function () use ($schedule) {
            $schedule();

            return 'ok';
        });

        $this->post('later')->assertOk();

        Exceptions::assertReported(LogicException::class);
        $this->assertSame(0, CartItem::count());
    }

    public function test_after_an_http_call_code_runs_as_outside_the_middleware(): void
    {
        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->post('cart');

        $this->assertNull(CartItem::create()->guest_id);
        $this->assertNull(Morpheus::guest());
    }

    #[DefineEnvironment('useQueryIdentifier')]
    public function test_a_custom_identifier_replaces_the_header_and_cookie(): void
    {
        $this->get('guest?guest='.self::GUEST)->assertExactJson(['guest' => self::GUEST]);

        $this->post('cart')->assertHeader('X-Seen', CartItem::sole()->guest_id)->assertCookieMissing(self::COOKIE);
    }

    #[DefineEnvironment('useDecoratingIdentifier')]
    public function test_a_custom_identifier_can_decorate_the_header_and_cookie(): void
    {
        $this->post('cart')->assertHeader('X-Decorated', CartItem::sole()->guest_id)->assertCookie(self::COOKIE);
    }

    #[DefineEnvironment('useInvalidIdentifier')]
    public function test_a_custom_identifier_must_implement_the_contract(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->app->make(GuestIdentifier::class);
    }

    #[DefineEnvironment('turnOffHeader')]
    public function test_the_header_can_be_turned_off(): void
    {
        $this->getJson('api/guest', [self::HEADER => $this->headerToken()])->assertExactJson(['guest' => null]);

        $this->postJson('api/cart')->assertHeaderMissing(self::HEADER)->assertCookie(self::COOKIE);
    }

    #[DefineEnvironment('turnOffCookie')]
    public function test_the_cookie_can_be_turned_off(): void
    {
        $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $this->cookieToken());

        $this->getJson('api/guest')->assertExactJson(['guest' => null]);

        $this->postJson('api/cart')->assertCookieMissing(self::COOKIE)->assertHeader(self::HEADER);
    }

    #[DefineEnvironment('turnOffCookie')]
    public function test_with_the_cookie_turned_off_a_token_login_clears_only_the_header(): void
    {
        $user = $this->user();

        $this->getJson('api/guest', ['Authorization' => "Bearer {$user->id}", self::HEADER => $this->headerToken()])
            ->assertHeader(self::HEADER, '')
            ->assertCookieMissing(self::COOKIE);
    }

    public function test_the_middleware_joins_kernel_groups_and_router_only_groups(): void
    {
        config(['morpheus.middleware' => ['web', 'custom']]);
        $this->app->forgetInstance(Kernel::class);

        $this->assertContains(IdentifyGuest::class, $this->app->make(Kernel::class)->getMiddlewareGroups()['web']);
        $this->assertContains(IdentifyGuest::class, $this->app->make(Router::class)->getMiddlewareGroups()['custom']);
    }

    #[DefineEnvironment('leaveOutMiddleware')]
    public function test_the_middleware_can_be_left_out(): void
    {
        $this->withUnencryptedCookie(self::COOKIE, $this->cookieToken())->get('guest')->assertExactJson(['guest' => null]);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function guardOrders(): iterable
    {
        yield 'web first' => [['web', 'sanctum'], 'session'];
        yield 'sanctum first' => [['sanctum', 'web'], 'token'];
    }

    /**
     * @param  list<string>  $guards
     */
    #[DataProvider('guardOrders')]
    public function test_the_user_comes_from_the_first_configured_guard_that_has_one(array $guards, string $expected): void
    {
        config(['morpheus.guards' => $guards]);
        $users = ['session' => $this->user(), 'token' => $this->user()];
        $this->actingAs($users['session'], 'web');
        $this->actingAs($users['token'], 'sanctum');

        $this->assertTrue(Morpheus::user()?->is($users[$expected]));
    }

    protected function useSessionCookieSettings($app): void
    {
        $app['config']->set([
            'session.path' => '/shop',
            'session.domain' => '.example.com',
            'session.secure' => true,
            'session.same_site' => 'none',
            'session.partitioned' => true,
        ]);
    }

    protected function useQueryIdentifier($app): void
    {
        $app['config']->set('morpheus.identifier', QueryIdentifier::class);
    }

    protected function useDecoratingIdentifier($app): void
    {
        $app['config']->set('morpheus.identifier', DecoratingIdentifier::class);
    }

    protected function useInvalidIdentifier($app): void
    {
        $app['config']->set('morpheus.identifier', User::class);
    }

    protected function turnOffHeader($app): void
    {
        $app['config']->set('morpheus.header', null);
    }

    protected function turnOffCookie($app): void
    {
        $app['config']->set('morpheus.cookie', null);
    }

    protected function leaveOutMiddleware($app): void
    {
        $app['config']->set('morpheus.middleware', []);
    }

    /**
     * As public/index.php does: the response is sent before the kernel terminates.
     */
    private function serve(Request $request): void
    {
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        ob_start();
        $response->sendContent();
        ob_end_clean();
        $kernel->terminate($request, $response);
    }
}
