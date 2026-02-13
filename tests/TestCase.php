<?php

namespace Morpheus\Tests;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Morpheus\Exceptions\TransferFailed;
use Morpheus\Facades\Morpheus;
use Morpheus\Guest;
use Morpheus\Http\GuestTokens;
use Morpheus\Http\GuestTransport;
use Morpheus\MorpheusServiceProvider;
use Morpheus\Testing\InteractsWithGuests;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\Fixtures\Draft;
use Morpheus\Tests\Fixtures\Note;
use Morpheus\Tests\Fixtures\Profile;
use Morpheus\Tests\Fixtures\User;
use Morpheus\TransferReport;
use Morpheus\TransferRules;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use InteractsWithGuests;

    protected const string GUEST = '9b2f1c3e-6d4a-4f8b-9c1d-2e3f4a5b6c7d';

    protected const string OTHER_GUEST = 'e7c3a0f2-1b4d-4c6e-8f9a-0b1c2d3e4f5a';

    protected const string COOKIE = 'morpheus_guest';

    protected const string HEADER = 'X-Guest-Token';

    /** @var array<class-string, Closure(TransferRules): mixed> */
    private static array $rules = [];

    protected function getPackageProviders($app): array
    {
        return [MorpheusServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $driver = env('MORPHEUS_TEST_DB_CONNECTION', 'sqlite');
        $connection = match ($driver) {
            'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
            'mysql', 'mariadb', 'pgsql' => [
                'driver' => $driver,
                'host' => env('MORPHEUS_TEST_DB_HOST', '127.0.0.1'),
                'port' => env('MORPHEUS_TEST_DB_PORT', $driver === 'pgsql' ? 5432 : 3306),
                'database' => 'morpheus_test',
                'username' => env('MORPHEUS_TEST_DB_USERNAME', 'root'),
                'password' => env('MORPHEUS_TEST_DB_PASSWORD', ''),
            ],
            default => throw new \InvalidArgumentException('Unsupported MORPHEUS_TEST_DB_CONNECTION.'),
        };

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $connection);
        $app['config']->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('auth.guards.sanctum', ['driver' => 'bearer', 'provider' => 'users']);
        $app['config']->set('morpheus.models', [CartItem::class, Draft::class, Note::class, Profile::class]);
    }

    /**
     * Without Testbench's rollback after each test, which makes MySQL several times slower.
     */
    protected function defineDatabaseMigrations(): void
    {
        Schema::dropAllTables();
        Artisan::call('migrate', ['--path' => __DIR__.'/Fixtures/migrations', '--realpath' => true]);
    }

    /**
     * The same routes for browsers (web) and API clients (api).
     */
    protected function defineRoutes($router): void
    {
        $routes = function (Router $router) {
            $router->get('guest', fn () => ['guest' => Morpheus::guest()?->id]);
            $router->post('cart', fn (Request $request) => CartItem::create(['product_id' => $request->integer('product_id', 1)]));
            $router->post('cart/pair', fn () => [CartItem::create(['product_id' => 1]), CartItem::create(['product_id' => 2])]);
            $router->get('cart', fn () => CartItem::ownedByCurrentOwner()->pluck('product_id'));
            $router->post('login/{id}', fn (string $id) => Auth::login(User::findOrFail($id)));
            $router->get('me', fn (Request $request) => ['id' => $request->user()->id])->middleware('auth:sanctum');
        };

        $router->middleware('web')->group($routes);
        $router->middleware('api')->prefix('api')->group($routes);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Stands in for Sanctum or Passport: a token guard that fires no Login event.
        Auth::viaRequest('bearer', fn (Request $request) => User::find($request->bearerToken()));
    }

    protected function tearDown(): void
    {
        self::$rules = [];

        parent::tearDown();
    }

    /**
     * @param  class-string  $model
     * @param  Closure(TransferRules): mixed  $rules
     */
    protected function rules(string $model, Closure $rules): void
    {
        self::$rules[$model] = $rules;
    }

    /**
     * @param  class-string  $model
     * @return (Closure(TransferRules): mixed)|null
     */
    public static function rulesFor(string $model): ?Closure
    {
        return self::$rules[$model] ?? null;
    }

    protected function cookieToken(string $id = self::GUEST): string
    {
        return app(GuestTokens::class)->issue(Guest::from($id), GuestTransport::Cookie);
    }

    protected function headerToken(string $id = self::GUEST): string
    {
        return app(GuestTokens::class)->issue(Guest::from($id), GuestTransport::Header);
    }

    protected function assertGuestCookie(TestResponse $response, string $id = self::GUEST): void
    {
        $token = $response->getCookie(self::COOKIE, decrypt: false)?->getValue();
        $this->assertSame($id, app(GuestTokens::class)->read($token, GuestTransport::Cookie)?->id);
    }

    protected function assertGuestHeader(TestResponse $response, string $id = self::GUEST): void
    {
        $token = $response->headers->get(self::HEADER);
        $this->assertSame($id, app(GuestTokens::class)->read($token, GuestTransport::Header)?->id);
    }

    protected function user(): User
    {
        return User::create();
    }

    protected function transfer(User $user, string $guest = self::GUEST): TransferReport
    {
        return Guest::from($guest)->transferTo($user);
    }

    protected function transferFailure(User $user): TransferFailed
    {
        try {
            $this->transfer($user);
        } catch (TransferFailed $e) {
            return $e;
        }

        $this->fail('The transfer should have failed.');
    }
}
