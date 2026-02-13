# Transfers

A transfer gives a guest's records to a user, following each model's [rules](rules.md). Only records that have no user yet are transferred.

## When transfers run

With `auto_transfer` on (the default), you don't call anything:

| Login | When the transfer runs |
| --- | --- |
| Session&nbsp;login | During the login request, on Laravel's `Login` event |
| Registration | During the registration request, when it logs the user in |
| Token&nbsp;login | At the start of the first request that sends both the authentication token and the guest token |

Session logins include Breeze, Fortify, Jetstream, Sanctum's SPA authentication, `Auth::login()` and remember-me cookies.

Sanctum tokens and Passport fire no `Login` event. For them, the `IdentifyGuest` middleware transfers the guest on the first request where a token guard has a user and the client still sends the guest token. JWT guards that fire `Login` when they issue a token, such as php-open-source-saver/jwt-auth's, transfer during the login request, like a session login.

Only logins on the configured `guards` transfer the guest. `IdentifyGuest` reads the guest token before authentication runs, so a login on a route in the `web` or `api` group transfers at once. For logins elsewhere, see [Logins that arrive without the guest token](#logins-that-arrive-without-the-guest-token).

On a session guard, setting a user with `Auth::setUser()`, `Auth::once()`, `Auth::onceBasic()` or `actingAs()` does not fire `Login`. Impersonation code that calls `login()` does fire it. Protect those routes with [WithoutGuests](customizing.md#admin-panels-and-webhooks). A session user that Sanctum's guard also returns, as on an SPA request, isn't a token login either. Call `transferTo()` yourself if such a route should take over a guest's records.

To transfer during the request that issues a token, so its response already tells the app to drop the guest token, call `transferTo()` there. Unlike an automatic transfer, it throws on failure. Wrap it in `rescue()` to report a failure and still log the user in:

```php
// After checking the credentials
rescue(fn () => Morpheus::guest()?->transferTo($user));

return ['token' => $user->createToken('app')->plainTextToken];
```

### Logins that arrive without the guest token

Some logins can't see the guest token:

- a cross-site POST, such as Sign in with Apple's `form_post` response or a SAML POST binding, which a `SameSite=Lax` cookie isn't sent with;
- a link from an email or another site, when `same_site` is `strict`;
- a login route without the `IdentifyGuest` middleware.

Morpheus then notes the login in the session. The next request through `IdentifyGuest` that sends a guest token transfers that guest, if the same user is still logged in on the same guard. That is usually the page the login redirects to. Requests in between that send no guest token, like the redirect after a `strict` login, leave the note in place. It is used once: a guest token sent later isn't transferred.

### Inside a database transaction

An automatic transfer that starts inside a database transaction, such as a registration wrapped in `DB::transaction()`, runs once the transaction commits. If it rolls back, nothing is transferred and the guest is kept. Laravel leaves the user logged in after such a rollback, so call `Auth::logout()` when you catch it.

If your transaction wraps the `IdentifyGuest` middleware, as when every request runs in a transaction, the response is ready before the commit. It still carries the guest token, and the next request tells the client to drop it.

Transfers for token logins, and for logins finished on a later request, don't wait for your transaction: the user is already saved. Only forgetting the guest waits for the commit.

`transferTo()` runs at once, inside your transaction:

- Its writes on your transaction's connection commit or roll back with your transaction. Its writes on other connections commit when the transfer ends, and a rollback doesn't undo them.
- A nonempty transfer keeps the current guest until commit. An empty transfer forgets the guest immediately. For records created while waiting, see [Forgetting the guest](#forgetting-the-guest).
- Its [locks](#locks) are held until your transaction ends.

## Choosing when to transfer

To transfer at another moment, set `auto_transfer` to `false` and call `transferTo()` yourself.

With `auto_transfer` off, you can transfer only when a guest registers, and not when they log in to an existing account. Listen for `Registered`:

```php
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Morpheus\Facades\Morpheus;

Event::listen(function (Registered $event) {
    rescue(fn () => Morpheus::guest()?->transferTo($event->user));
});
```

To ask for consent, keep automatic transfers disabled. Show a [preview](#previewing) after login. This example assumes the cart uses the built-in move or merge rules.

```php
$report = Morpheus::guest()?->previewTransferTo($request->user());
$cartItems = $report?->forModel(CartItem::class)->total() ?? 0;
```

```php
Route::post('/guest/claim', function (Request $request) {
    $request->validate(['accept' => ['required', 'boolean']]);

    if ($request->boolean('accept')) {
        Morpheus::guest()?->transferTo($request->user());
    } else {
        Morpheus::forgetGuest();
    }

    return back();
})->middleware('auth');
```

Explain every model included in the decision. `transferTo()` processes all configured models, and `forgetGuest()` clears the credential for all of them. Until you call either, a logged-in visitor keeps the guest token, and their new records get their user ID.

## Guest orders placed on another device

Transfers follow the guest ID, not an email address. A guest who checks out on their phone and registers on their laptop has two guest IDs, and only the laptop's records transfer. To claim the phone's orders by email, wait until the address is verified. Otherwise anyone could register with someone else's address and receive their orders:

```php
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Event;

Event::listen(function (Verified $event) {
    Order::ownedByAnyGuest()
        ->where('email', $event->user->email)
        ->update(['user_id' => $event->user->id]);
});
```

## Transferring by hand

`transferTo()` transfers a guest at once, whether `auto_transfer` is on or not:

```php
use Morpheus\Facades\Morpheus;
use Morpheus\Guest;

Morpheus::guest()?->transferTo($user);              // the current guest
$report = Guest::from($guestId)->transferTo($user); // any guest, as in a support tool
```

Pass a saved user. Morpheus checks that the authentication ID is an integer or a string and throws `InvalidArgumentException` otherwise. It does not check whether that ID exists in the database.

### In a queued job

`transferTo()` works in a job as anywhere else. Pass the job the guest ID. The queue stores it; see [Limits](security.md#limits).

```php
public function __construct(public string $guestId, public User $user) {}

public function handle(): void
{
    Guest::from($this->guestId)->transferTo($this->user);
}
```

A failed job can be [retried](#transactions-and-locks). The guest isn't the current guest in a job, so the job doesn't forget it. If you queue transfers at login, set `auto_transfer` to `false` and call `Morpheus::forgetGuest()` in the request that dispatches the job.

## Previewing

```php
$report = Morpheus::guest()?->previewTransferTo($user);
```

A preview counts what a transfer would change. Matches are looked up and merge strategies run as in a real transfer, but `using()` handlers and `merging()` callbacks are skipped and nothing is written. Morpheus takes no transfer locks, opens no transaction, emits no `GuestTransferred` event and keeps the guest. Eloquent can still fire retrieval events. Keep resolvers and read hooks free of writes.

## The report

`transferTo()` and `previewTransferTo()` return a `Morpheus\TransferReport`:

```php
$report->moved();                   // records given to the user as they were
$report->merged();                  // records merged into one of the user's and deleted
$report->handled();                 // records passed to a using() handler
$report->forModel(CartItem::class); // one model's TransferCount, empty if it had none
$report->countsByModel();           // [CartItem::class => TransferCount, ...]
$report->isEmpty();                 // nothing moved, merged or handled
$report->isPreview();               // true for previewTransferTo()
$report->guest;                     // the Guest
$report->userId;                    // the user's auth identifier
```

`userId` is the user's auth identifier even for a model that [stores another ID](models.md#records-owned-by-a-team-or-another-model), so you can rerun a transfer with the [command](#the-command).

Each `Morpheus\TransferCount` has `moved`, `merged` and `handled` properties, and `total()` and `isEmpty()`. Models with nothing to transfer are left out of `countsByModel()`. The report is immutable. `toArray()` and JSON have this shape:

```json
{
    "guest_id": "9b2f1c3e-6d4a-4f8b-9c1d-2e3f4a5b6c7d",
    "user_id": 42,
    "preview": false,
    "models": {
        "App\\Models\\CartItem": { "moved": 2, "merged": 1, "handled": 0 }
    }
}
```

The array contains the guest ID; see [Security](security.md).

## Transactions and locks

A transfer runs in one transaction per database connection its models use. The transactions are nested, so a failure before they commit rolls all of them back. They aren't committed atomically, though: see [several connections](databases.md#several-connections).

With `transactions` set to `false`, there is no transaction. A failure keeps whatever was transferred before it, and reads may go to a lagging [read replica](databases.md#read-replicas).

A retry selects only guest rows that remain unclaimed. A merge can still update the destination user’s records. If transactions were disabled, reconcile partial writes before retrying. A cancelled save after deleting a duplicate can leave its contribution missing.

### Locks

A cache lock for the guest, and one for each user ID the transfer writes, keep a double-clicked login or two devices logging in at once from transferring the same records twice. A transfer waits up to `lock_wait_seconds` (10) for them, then fails with `TransferFailed`.

A lock expires `lock_seconds` (60) after it is taken. Raise it above your slowest transfer. Before committing, a transfer checks its locks; if one expired, it rolls back and throws `TransferFailed` with a `Morpheus\Exceptions\LockExpired` as the previous exception.

Inside your own transaction, the locks last until that transaction ends, so it must also end within `lock_seconds`. If a lock expires first, Morpheus can't stop the commit and reports a `LockExpired` instead.

A second transfer of the same guest or user inside your transaction reuses the locks after checking that they are still held. Morpheus never releases a lock that another process has taken since.

The locks use the `lock_store` cache store. With several servers, it must be one they all share, and it must support locks: a store without them, such as `apc`, throws an `InvalidArgumentException` when a transfer or preview starts. Laravel's `database` store on PostgreSQL needs care when you transfer inside your own transaction; see [Databases](databases.md#cache-locks).

## Forgetting the guest

After transferring the current request's guest, Morpheus forgets it, and the response tells the client to drop the guest token. This happens even when there was nothing to transfer.

It waits until the transfer has committed on every connection it wrote to. If one of those transactions rolls back, the guest stays current and the client keeps its token. A transfer that wrote nothing forgets the guest at once, since no rollback can give it records back.

Until then the guest stays current, so records created later in your transaction still get its guest ID. When the transaction commits, Morpheus transfers those to the same user before it forgets the guest, and dispatches a second `GuestTransferred` for them. If that transfer fails, it is reported and the guest is kept.

A failed transfer keeps the guest, so its records aren't lost: the next login retries a session login's transfer, and the next request retries a token login's. Transferring any other guest, or a preview, doesn't forget the current guest.

## Failures

When a transfer fails, `transferTo()` throws `Morpheus\Exceptions\TransferFailed`, with the original exception as its previous one. The `guest` and `userId` properties are available to trusted code for a [retry](#the-command). The built-in reporter logs the user ID and the class of the cause. It handles the exception before Laravel runs application reporting callbacks. The original exception may contain SQL bindings or credentials, so avoid logging it directly.

An automatic transfer that fails is reported, and the login goes on.

Misconfiguration throws as soon as a transfer or preview starts, before anything is locked. The exception isn't wrapped in `TransferFailed`, automatic transfers don't catch it, and the guest isn't forgotten. It is one of:

- a bad entry in [`models`](models.md#which-models-take-part);
- a [rule](rules.md) Morpheus can't apply;
- a user without an integer or string ID, such as an unsaved one;
- a `lock_store` without locks, a `lock_seconds` below 1 or a negative `lock_wait_seconds`.

Each throws an `InvalidArgumentException`, except a second strategy on one model, which throws a `LogicException`.

## Events

Both events are in the `Morpheus\Events` namespace.

| Event | When | Properties |
| --- | --- | --- |
| `GuestCreated` | A visitor becomes a guest | `guest` |
| `GuestTransferred` | A transfer has committed | `guest`, `user`, `report` |

`GuestTransferred` is dispatched after every transfer, including one with nothing to transfer; check `$event->report->isEmpty()` to skip those. It waits until the transfer has committed on every connection it wrote to, and isn't dispatched if one of them rolls back. Previews don't dispatch it. For queued listeners, the user is serialized as an ID when it is an Eloquent model. To unit-test a listener, see [Testing](testing.md#testing-a-listener).

## The command

Start with a [preview](#previewing). Replace the example UUID with the guest ID from trusted storage and `42` with the user’s authentication ID. The command accepts UUIDs in either case. Never pass a client token.

```bash
php artisan morpheus:transfer 9b2f1c3e-6d4a-4f8b-9c1d-2e3f4a5b6c7d 42 --dry-run
```

Check the destination account and the counts for each model. To perform the transfer, omit `--dry-run`. This example explicitly selects the `web` guard.

```bash
php artisan morpheus:transfer 9b2f1c3e-6d4a-4f8b-9c1d-2e3f4a5b6c7d 42 --guard=web
```

Both commands report moved, merged and handled counts per model. The user argument identifies the account. Each model’s `userIdFor()` determines the ID stored on its records.

The user is looked up through the user provider of a guard. `--guard` must be one of `morpheus.guards` that your app defines, and defaults to the first of them. A guard without a provider of its own, such as Sanctum's, uses the default guard's provider.

The command prints one error line and fails when the guest ID isn't a UUID, the guard isn't allowed, the user isn't found, or the transfer fails. Lock timeouts prompt a retry. Other transfer failures show a generic message to avoid leaking sensitive exception details. [Misconfiguration](#failures) throws as it does elsewhere. A custom [identifier](customizing.md#carrying-the-guest-id-another-way) whose guest IDs aren't UUIDs can't use the command.
