# Customizing

## Middleware groups

The `IdentifyGuest` middleware is added to the groups in the `middleware` option. To enable it only for web routes, set `middleware` to `['web']`. For manual placement, set it to `[]` and add this line inside the existing `withMiddleware` callback in `bootstrap/app.php`.

```php
$middleware->web(append: [\Morpheus\Http\Middleware\IdentifyGuest::class]);
```

Morpheus places `IdentifyGuest` before authentication and route model binding in the middleware priority, so both already see the current guest. A binding can then load only the visitor's own records:

```php
use App\Models\CartItem;
use Illuminate\Support\Facades\Route;

Route::bind('cartItem', function (string $id) {
    return CartItem::ownedByCurrentOwner()->findOrFail($id);
});

Route::delete('/cart/{cartItem}', [CartController::class, 'destroy']);
```

Outside the middleware there is no guest, so a record created there by a visitor who isn't logged in gets neither a guest ID nor a user ID. A logged-in user's records still get their user ID.

## Admin panels and webhooks

Some routes have visitors who aren't customers: an admin panel such as Filament or Nova, a webhook, a health check. Add `Morpheus\Http\Middleware\WithoutGuests` to them so no guest is created there and records created there get no guest ID. The middleware leaves the guest cookie untouched. Logging in on those routes does not transfer guest records.

```php
use Morpheus\Http\Middleware\WithoutGuests;

Route::post('/webhooks/stripe', StripeWebhookController::class)
    ->middleware(WithoutGuests::class);
```

In a Filament panel, make it persistent so it also runs on the panel's Livewire requests, which go through the `web` group:

```php
use Filament\Panel;
use Morpheus\Http\Middleware\WithoutGuests;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->middleware([WithoutGuests::class], isPersistent: true);
}
```

In Nova, add it to the `middleware` and `api_middleware` arrays in `config/nova.php`.

`WithoutGuests` only stops guests. If your admins log in on one of the configured `guards`, such as Filament's default `web` guard, Morpheus treats them as logged-in users, and a record an admin creates gets the admin's user ID. To create a record for a customer, create it through the customer's relation. That sets the user ID even though it isn't fillable, and the trait keeps a user ID that is already set:

```php
$customer->orders()->create(['total' => 4200]);
```

A record that should have no owner at all can be saved with `saveQuietly()`, which skips model events and so the trait. Alternatively, give the panel its own guard and leave it out of `guards`.

## Multi-tenant apps

Initialize the tenant before `IdentifyGuest` runs. On a token login, `IdentifyGuest` looks up the user and transfers the guest before the route's other middleware, such as `auth:sanctum`, runs. A tenancy middleware on the route would switch to the tenant's database too late, and the transfer would run against the central database. Put your tenancy middleware first in the middleware priority, in a service provider's `boot()` method:

```php
use Illuminate\Foundation\Http\Kernel;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;

$this->app->make(Kernel::class)
    ->prependToMiddlewarePriority(InitializeTenancyByDomain::class);
```

Options can differ per tenant. Set them before `IdentifyGuest` runs or the transfer starts, for example in the same tenancy bootstrapper; see [Changing options at runtime](configuration.md#changing-options-at-runtime).

A guest ID only means something to the tenant that issued it, since the records it owns live in that tenant's tables. With tenants on separate domains, the browser keeps a separate cookie for each.

## Carrying the guest ID another way

To carry the guest ID some other way, implement `Morpheus\Contracts\GuestIdentifier` and set the `identifier` option to the class. It replaces the header and the cookie, and is resolved from the container:

```php
namespace Morpheus\Contracts;

use Illuminate\Http\Request;
use Morpheus\Guest;
use Symfony\Component\HttpFoundation\Response;

interface GuestIdentifier
{
    public function read(Request $request): ?Guest;

    // Send the guest credential to the client. Runs on every response of a request
    // that has a guest.
    public function attach(Request $request, Response $response, Guest $guest): void;

    // Tell the client to drop the guest credential.
    public function forget(Request $request, Response $response, Guest $guest): void;
}
```

`read()` decides which values are accepted. The default implementation, `Morpheus\Http\HeaderCookieIdentifier`, verifies an encrypted, expiring token. Your identifier must authenticate the credential, enforce expiry and keep cookie credentials out of response headers. Morpheus compares guest IDs exactly as `read()` returns them. The [`morpheus:transfer` command](transfers.md#the-command) only accepts UUIDs, and lower-cases them.

To keep the header and the cookie and add to them, inject `HeaderCookieIdentifier` and wrap it. Resolve it through the container and call its `read()` method before `attach()` or `forget()` so it can remember which transport supplied the guest. For example, the following decorator adds a marker for clients that need to distinguish guests from other visitors.

```php
namespace App\Support;

use Illuminate\Http\Request;
use Morpheus\Contracts\GuestIdentifier;
use Morpheus\Guest;
use Morpheus\Http\HeaderCookieIdentifier;
use Symfony\Component\HttpFoundation\Response;

class MarkedGuestIdentifier implements GuestIdentifier
{
    public function __construct(
        private HeaderCookieIdentifier $identifier,
    ) {}

    public function read(Request $request): ?Guest
    {
        return $this->identifier->read($request);
    }

    public function attach(Request $request, Response $response, Guest $guest): void
    {
        $this->identifier->attach($request, $response, $guest);
        $response->headers->set('X-Is-Guest', 'true');
    }

    public function forget(Request $request, Response $response, Guest $guest): void
    {
        $this->identifier->forget($request, $response, $guest);
    }
}
```

```php
// config/morpheus.php
'identifier' => \App\Support\MarkedGuestIdentifier::class,
```
