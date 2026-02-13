<?php

namespace Morpheus;

use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Morpheus\Console\TransferCommand;
use Morpheus\Contracts\GuestIdentifier;
use Morpheus\Http\GuestTokens;
use Morpheus\Http\HeaderCookieIdentifier;
use Morpheus\Http\Middleware\IdentifyGuest;
use Morpheus\Http\Middleware\WithoutGuests;
use Morpheus\Identity\Guards;
use Morpheus\Identity\VisitorState;
use Morpheus\Transfer\AutoTransfer;
use Morpheus\Transfer\ModelFinder;
use Morpheus\Transfer\OpenTransactions;
use Morpheus\Transfer\TransferLocks;
use Morpheus\Transfer\Transferor;

final class MorpheusServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/morpheus.php', 'morpheus');

        $this->app->bind(GuestTokens::class, fn (Application $app) => new GuestTokens(
            $app->make('encrypter'),
            self::integer('morpheus.token_lifetime'),
        ));
        $this->app->bind(HeaderCookieIdentifier::class, $this->makeHeaderCookieIdentifier(...));
        $this->app->scoped(GuestIdentifier::class, $this->makeIdentifier(...));
        $this->app->scoped(CurrentVisitor::class);
        $this->app->bind(Guards::class, $this->makeGuards(...));
        $this->app->bind(OpenTransactions::class, $this->makeOpenTransactions(...));
        $this->app->scoped(TransferLocks::class, $this->makeTransferLocks(...));
        $this->app->bind(Transferor::class, $this->makeTransferor(...));
        $this->app->bind(AutoTransfer::class, $this->makeAutoTransfer(...));
    }

    public function boot(): void
    {
        $this->excludeGuestCookieFromEncryption();
        $this->registerMiddleware();
        $this->registerBlueprintMacros();

        Event::listen(Login::class, AutoTransfer::class);

        if ($this->app->runningInConsole()) {
            $this->commands([TransferCommand::class]);
            $this->publishes([
                __DIR__.'/../config/morpheus.php' => config_path('morpheus.php'),
            ], 'morpheus-config');
        }
    }

    private function makeHeaderCookieIdentifier(Application $app): HeaderCookieIdentifier
    {
        return new HeaderCookieIdentifier(
            cookies: $app->make('cookie'),
            tokens: $app->make(GuestTokens::class),
            header: self::optionalString('morpheus.header'),
            cookie: self::optionalString('morpheus.cookie'),
            cookieLifetime: self::integer('morpheus.cookie_lifetime'),
            partitioned: Config::boolean('session.partitioned', false),
        );
    }

    private function makeIdentifier(Application $app): GuestIdentifier
    {
        $class = self::optionalString('morpheus.identifier') ?? HeaderCookieIdentifier::class;
        $identifier = $app->make($class);

        if (! $identifier instanceof GuestIdentifier) {
            throw new InvalidArgumentException("[{$class}] in morpheus.identifier must implement ".GuestIdentifier::class.'.');
        }

        return $identifier;
    }

    private function makeGuards(Application $app): Guards
    {
        return new Guards(
            auth: $app->make('auth'),
            configured: self::strings('morpheus.guards'),
            definitions: Config::array('auth.guards'),
            defaultGuard: self::optionalString('auth.defaults.guard'),
        );
    }

    private function makeOpenTransactions(Application $app): OpenTransactions
    {
        return new OpenTransactions($app->make('db.transactions'));
    }

    private function makeTransferLocks(Application $app): TransferLocks
    {
        $store = self::optionalString('morpheus.lock_store') ?? Config::string('cache.default');

        return new TransferLocks(
            store: $app->make('cache')->store($store),
            storeName: $store,
            transactions: $app->make(OpenTransactions::class),
            seconds: self::integer('morpheus.lock_seconds'),
            waitSeconds: self::integer('morpheus.lock_wait_seconds'),
        );
    }

    private function makeTransferor(Application $app): Transferor
    {
        return new Transferor(
            models: new ModelFinder(self::modelEntries()),
            locks: $app->make(TransferLocks::class),
            openTransactions: $app->make(OpenTransactions::class),
            visitor: $app->make(VisitorState::class),
            events: $app->make('events'),
            db: $app->make('db'),
            transactions: Config::boolean('morpheus.transactions'),
        );
    }

    private function makeAutoTransfer(Application $app): AutoTransfer
    {
        return new AutoTransfer(
            visitor: $app->make(VisitorState::class),
            guards: $app->make(Guards::class),
            openTransactions: $app->make(OpenTransactions::class),
            enabled: Config::boolean('morpheus.auto_transfer'),
        );
    }

    private function excludeGuestCookieFromEncryption(): void
    {
        $cookie = self::optionalString('morpheus.cookie');

        if ($cookie !== null) {
            EncryptCookies::except($cookie);
        }
    }

    private function registerMiddleware(): void
    {
        $this->callAfterResolving(HttpKernelContract::class, function (HttpKernelContract $kernel) {
            foreach (self::strings('morpheus.middleware') as $group) {
                $this->identifyGuestsIn($group, $kernel);
            }

            if ($kernel instanceof HttpKernel) {
                // Before auth, which can fire Login (remember-me, basic auth), so the
                // guest is known when it transfers; before bindings, so owner scopes see it.
                $kernel->addToMiddlewarePriorityBefore([AuthenticatesRequests::class, SubstituteBindings::class], IdentifyGuest::class);
                // WithoutGuests must flag the request before IdentifyGuest can transfer to a token user.
                $kernel->addToMiddlewarePriorityBefore(IdentifyGuest::class, WithoutGuests::class);
            }
        });
    }

    /**
     * Groups registered with Route::middlewareGroup() exist only on the router.
     */
    private function identifyGuestsIn(string $group, HttpKernelContract $kernel): void
    {
        if ($kernel instanceof HttpKernel && array_key_exists($group, $kernel->getMiddlewareGroups())) {
            $kernel->appendMiddlewareToGroup($group, IdentifyGuest::class);
        } else {
            $this->app->make(Router::class)->pushMiddlewareToGroup($group, IdentifyGuest::class);
        }
    }

    private function registerBlueprintMacros(): void
    {
        Blueprint::macro('guestId', function (string $column = 'guest_id') {
            return $this->string($column)->nullable()->index();
        });

        Blueprint::macro('dropGuestId', function (string $column = 'guest_id') {
            // SQLite can't drop an indexed column.
            $this->dropIndex([$column]);
            $this->dropColumn($column);
        });
    }

    /**
     * @return list<string>
     */
    private static function modelEntries(): array
    {
        $configured = Config::get('morpheus.models');

        if ($configured === null) {
            return ModelFinder::canSearch(app_path('Models')) ? [app_path('Models')] : [];
        }

        return array_values(array_filter((array) $configured, is_string(...)));
    }

    /**
     * @return list<string>
     */
    private static function strings(string $key): array
    {
        return array_values(array_filter(Config::array($key), is_string(...)));
    }

    /**
     * Also a numeric string, as env() returns.
     */
    private static function integer(string $key): int
    {
        $value = Config::get($key);

        return is_numeric($value) ? (int) $value : Config::integer($key);
    }

    private static function optionalString(string $key): ?string
    {
        return Config::get($key) === null ? null : Config::string($key);
    }
}
