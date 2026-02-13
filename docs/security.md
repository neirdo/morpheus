# Security

A guest token grants access to the guest’s records. Anyone holding a valid token can act as that guest and claim untransferred records at login. Keep tokens secret. The database stores a separate guest ID.

## What Morpheus does

| Risk | Protection |
| --- | --- |
| Guessing&nbsp;a&nbsp;guest&nbsp;ID | Guest IDs the server creates are random version 4 UUIDs. |
| Token exposure | The trait hides the guest ID in model JSON. The default identifier binds encrypted tokens to their transport. A valid cookie used as a fallback stays in an HttpOnly cookie. |
| Shared&nbsp;devices | After a transfer, the guest ID is forgotten, so the next person on the device starts fresh; see [Transfers](transfers.md#forgetting-the-guest). |
| Taking&nbsp;a&nbsp;user's&nbsp;records | A transfer only takes records with no user, so a known guest ID can't pull records out of an account. |
| Admin&nbsp;logins | Only configured guards participate. Impersonation can trigger a transfer if it fires `Login`. Use [WithoutGuests](customizing.md#admin-panels-and-webhooks) on staff routes. For guard behavior, see [Transfers](transfers.md#when-transfers-run). |
| Leaking&nbsp;it&nbsp;in&nbsp;errors | `TransferFailed` names the user but not the guest ID. `Guest::from()` marks the ID as a sensitive parameter, so PHP leaves it out of stack traces of that call. |

## What you should do

- **Keep tokens and IDs private.** Redact guest headers and cookies in proxies, traces and error monitoring. Keep IDs out of URLs and public responses, including serialized transfer reports. Only call `Guest::from()` on trusted data.
- **Use HTTPS**, and set `SESSION_SECURE_COOKIE=true` in production so the cookie isn't sent in the clear.
- **Authorize guest routes.** Route model binding doesn't check ownership. Load records with `ownedByCurrentOwner()`, or use `isOwnedByCurrentOwner()` in a policy; see [Models](models.md#authorization).
- **Bypass shared caches** for routes serving guest data. The built-in identifier marks responses that set or clear credentials private and non-storable. Ensure proxies respect those directives.
- **Keep CSRF protection on guest routes** if you set `same_site` to `none`, as for an [embedded app](guests.md#apps-embedded-in-an-iframe): the cookie then goes with cross-site requests. The `web` group has it.
- **Keep guards to one kind of user.** Every guard in `guards` must find its users in the same table; see [Several kinds of user](guests.md#several-kinds-of-user).
- **Mind admin panels.** Records an admin creates can get a guest ID or the admin's user ID; see [Admin panels](customizing.md#admin-panels-and-webhooks).

## Limits

- **A copied token remains valid until expiry.** Forgetting a guest instructs the current client to delete its token. A previously issued token can still be replayed and renewed. Protect against token theft and injection. Use a custom [identifier](customizing.md#carrying-the-guest-id-another-way) with server-side revocation for immediate invalidation.
- **A failed transfer keeps the token.** So that the records aren't lost, the browser keeps the token after a failed transfer, also after logging out. If someone else logs in on that device before a transfer succeeds, they receive the records. To rule that out, call `Morpheus::forgetGuest()` in your logout action; the guest's records then stay unclaimed.
- **Protect queues and diagnostics.** Queued listeners may store the guest ID. The default failure reporter logs the user ID and cause class. Custom reporting, SQL bindings and the original exception can still contain sensitive data. Guest locks use a SHA-256 digest of the guest ID.
- **Transferred records keep their guest ID.** Use `originatedFromGuest()` only for trusted historical lookups. Use `ownedByGuest()` for records still owned by that guest.

## Privacy

A guest ID identifies a browser or a device, so treat it as personal data. Morpheus stores it in these places:

| Where | How long |
| --- | --- |
| The&nbsp;guest&nbsp;ID&nbsp;column | Until you delete the record, also after a transfer |
| The&nbsp;`morpheus_guest`&nbsp;cookie | `cookie_lifetime` after the visitor's last request, 30 days by default |
| Guest lock digest | Until release or cache eviction after expiry |
| Header token | Valid for `token_lifetime` minutes from issue. The client controls retention |
| The&nbsp;queue | Queued `GuestTransferred` listeners, until they run |

By default, the first write creates the guest and issues a token. Calling `ensureGuest()` can create the guest earlier.

To delete only records the guest still owns, use a guest ID from a verified request or trusted storage. Transferred records survive this deletion.

```php
CartItem::ownedByGuest(Guest::from($guestId))->delete();
```

To delete abandoned guest records on a schedule, see [Models](models.md#abandoned-guest-records). To unlink transferred records from the guest ID, clear the column once the transfer has committed:

```php
use Illuminate\Support\Facades\Event;
use Morpheus\Events\GuestTransferred;

Event::listen(function (GuestTransferred $event) {
    CartItem::originatedFromGuest($event->guest)
        ->ownedByUser($event->user)
        ->update(['guest_id' => null]);
});
```
