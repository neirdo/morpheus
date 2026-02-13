# Guests

A guest is a visitor who isn't logged in, known by a guest ID (a UUID). Morpheus creates the guest the first time the visitor creates a record with the [trait](models.md#the-trait), so crawlers and one-page visits leave nothing behind.

## How the guest ID travels

The guest ID identifies records in your database. Clients receive an opaque token instead. Morpheus uses [Laravel encryption](https://laravel.com/docs/12.x/encryption) to authenticate and encrypt the ID, expiry and transport together. All servers handling the same guests need the same application keys. Never log tokens or accept them through URLs.

The `Morpheus\Http\Middleware\IdentifyGuest` middleware runs on the `web` and `api` groups. It ignores expired, malformed and unauthenticated tokens. Header tokens work only in the header and cookie tokens only in the cookie. A raw guest ID cannot authenticate a request.

| Request | Where a guest token is returned |
| --- | --- |
| Valid `X-Guest-Token` header, with or without a cookie | Header |
| Valid `morpheus_guest` cookie with no valid header | HttpOnly cookie, even with an empty or malformed header |
| No valid token, header present | Header if a guest is created |
| No valid token, header absent | Cookie if a guest is created |

If you disable a transport in the [config](configuration.md), clients use the remaining one. Each response for a current guest issues a fresh token valid for `token_lifetime` minutes, 30 days by default. Previous copies remain usable until their own expiry. A shorter lifetime limits how long an unused token stays valid. Clients that keep renewing a token can stay active indefinitely.

When a guest is [forgotten](transfers.md#forgetting-the-guest), a header client gets an empty header and any cookie that held that guest expires. A different guest's cookie stays untouched. This clears the client's copy without revoking other copies.

The default identifier marks responses that issue or clear tokens as `Cache-Control: private, no-store`. Keep that policy in downstream middleware and at your CDN.

### Browsers

Server-rendered pages, Livewire and Inertia need nothing: the browser keeps the cookie and sends it back. Morpheus returns the cookie token only through `Set-Cookie`. It never copies it into `X-Guest-Token`.

The cookie expires `cookie_lifetime` minutes after the visitor's last request, 30 days by default: each response renews it, as Laravel does for the session cookie. It is HttpOnly. Its `path`, `domain`, `secure`, `same_site` and `partitioned` settings come from `config/session.php`. The token is already encrypted. Morpheus excludes the cookie from Laravel's `EncryptCookies` middleware so API and web routes read the same value. Access requires both a valid token and a live cookie.

### Apps embedded in an iframe

Browsers that block third-party cookies drop both the session cookie and the guest cookie when your app runs in an iframe on another site, such as a Shopify app or a support widget. Make both cookies partitioned (CHIPS). The browser then keeps a separate cookie for each site that embeds your app:

```ini
SESSION_PARTITIONED_COOKIE=true
SESSION_SAME_SITE=none
SESSION_SECURE_COOKIE=true
```

The guest cookie follows these settings, also when it is expired after a transfer. A visitor who uses your widget on two sites is two guests. A widget that calls your app from JavaScript can carry the token in the header instead, as an [API client](#api-clients-and-mobile-apps) does, which also works in browsers without partitioned cookies.

### Single-page apps

An SPA served by your app, or on a subdomain such as `app.example.com` calling `api.example.com` with Sanctum's cookie authentication and `withCredentials`, needs nothing: the browser treats both as the same site, and stores and sends the cookie as it would for a page.

For an SPA on another domain that calls your API without cookies, use the header transport. Laravel's default `allowed_headers` in `config/cors.php` already lets the SPA send it; expose it so the SPA can read it in the response:

```php
'exposed_headers' => ['X-Guest-Token'],
```

### API clients and mobile apps

Send the `X-Guest-Token` header on every request: the stored token, or an empty value while you have none. The empty header on the first request is what tells Morpheus to answer in the header; without it, the new guest's token goes into a cookie.

Check the header on every response:

| Header in the response | What the client does |
| --- | --- |
| A&nbsp;value | Replace the stored token |
| Empty | Delete the stored token |
| Missing | Nothing |

For a browser client, restrict requests to your API origin. This example keeps the token in memory for the lifetime of the page. Use the HttpOnly cookie where possible if the cart needs to survive a reload.

```js
const apiOrigin = 'https://api.example.com';
let guestToken = '';

async function api(path, options = {}) {
    const url = new URL(path, apiOrigin);
    if (url.origin !== apiOrigin) throw new Error('Unexpected API origin');

    const headers = new Headers(options.headers);
    headers.set('X-Guest-Token', guestToken);

    const response = await fetch(url, {
        ...options,
        headers,
        credentials: 'omit',
        redirect: 'error',
    });

    const next = response.headers.get('X-Guest-Token');
    if (next !== null) guestToken = next;

    return response;
}
```

Use endpoints that return data directly. This helper rejects redirects to keep the token on the configured origin. Finish pending guest requests before logging in so a late response cannot restore a cleared token.

### Several requests at once

A new visitor whose first two requests each create a record, sent at the same time, becomes two guests. The client keeps only one of the two tokens, and the other guest's records are lost to it. If your page sends several writes when it loads, let one finish before sending the others, or create the guest while rendering the page with `Morpheus::ensureGuest()`.

## The current visitor

The `Morpheus\Facades\Morpheus` facade answers who the current visitor is:

```php
use Morpheus\Facades\Morpheus;

Morpheus::guest();       // Morpheus\Guest, or null
Morpheus::ensureGuest(); // the current guest, created if there isn't one yet
Morpheus::forgetGuest(); // stop recognizing the current guest
Morpheus::user();        // the logged-in user, or null
Morpheus::owner();       // the logged-in user, else the current guest, or null
```

To inject it instead, type-hint `Morpheus\CurrentVisitor`, which has the same methods:

```php
use Morpheus\CurrentVisitor;

public function __construct(private CurrentVisitor $visitor) {}
```

`guest()` returns the guest the client sent, or the one created during this request. It doesn't check whether a user is logged in: a logged-in user who still sends a token has a guest until it is [transferred](transfers.md#when-transfers-run).

`ensureGuest()` returns null for a logged-in user, outside the `IdentifyGuest` middleware, and on routes with [`WithoutGuests`](customizing.md#admin-panels-and-webhooks). The trait calls it when a guest creates a record. Call it yourself to create the guest early, as in [Several requests at once](#several-requests-at-once) and [streamed responses](#streamed-responses-and-work-after-the-response).

`forgetGuest()` forgets the current request's guest: the response tells the client to drop the token. The guest's records stay where they are.

`owner()` never creates a guest. It is what [`ownedByCurrentOwner()`](models.md#querying) and `isOwnedByCurrentOwner()` check.

### The `Guest` value

A `Morpheus\Guest` is a value: it holds the guest ID and doesn't touch the database. `Guest::from($id)` represents any guest, for example in a queued job or a support tool:

```php
use Morpheus\Guest;

$guest = Guest::from($guestId);    // an empty ID throws an InvalidArgumentException
$guest->id;                        // the guest ID, also what (string) $guest returns
$guest->is(Morpheus::guest());     // whether both have the same ID; false for null
$guest->transferTo($user);         // see Transfers
$guest->previewTransferTo($user);  // see Transfers

Guest::random();                   // a new guest with a random UUID
```

`Guest::from()` takes the ID as it is. Normalize trusted UUIDs to lowercase before passing them in.

### Streamed responses and work after the response

`IdentifyGuest` puts the token on the response when your route returns it. A guest created after that can't reach the client. That happens in the callback of a streamed response, in `defer()`, and in a job dispatched with `dispatchAfterResponse()`. Morpheus throws a `LogicException` there instead of creating a guest whose records nobody could find again.

A guest who already has an ID keeps working there. To let a new visitor create records in a stream, create the guest before you return it:

```php
use Morpheus\Facades\Morpheus;

Route::post('/chat', function () {
    Morpheus::ensureGuest();

    return response()->stream(function () {
        // Messages saved here get the guest's ID.
    });
});
```

## Logged-in users

A visitor is logged in when one of the `guards` in the config has a user. They are checked in order (`web`, `sanctum`, `api` by default), and guards your app doesn't define are skipped:

```php
Morpheus::user(); // the user on the first configured guard that has one, or null
```

Guards outside the list are ignored, so an admin panel on its own guard is never mistaken for a customer.

Morpheus never creates a guest for a logged-in user. A guest token the client sends is still read: that is how a request that logged in with a token [transfers](transfers.md#when-transfers-run) the guest.

A record created by a logged-in user stores their auth identifier in the user ID column. To store something else, such as their team's ID, see [Records owned by a team](models.md#records-owned-by-a-team-or-another-model).

### Several kinds of user

Every guard in the list must find its users in the same table, because the trait stores the user's ID in one user ID column whichever guard the user came from. With a `customers` guard next to a `users` guard, customer 5 and user 5 would share records.

If your app has two kinds of users who both create records, use Morpheus for one of them: list only that kind's guards, and add [`WithoutGuests`](customizing.md#admin-panels-and-webhooks) to the other kind's routes. Sanctum's guard without a `provider` accepts tokens from every model that uses `HasApiTokens`. If more than one model does, set `auth.guards.sanctum.provider`.

### Logging out

The guest token is forgotten when the guest is transferred at login, so after logging out the visitor has none. The next record they create starts a new guest. The user's records stay with the user. If the transfer failed, see [Limits](security.md#limits).
