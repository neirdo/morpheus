# Configuration

Publish the config file to change an option:

```bash
php artisan vendor:publish --tag=morpheus-config
```

| Option | Default | Description |
| --- | --- | --- |
| `models` | `null` | Class names, and directories to search for models that use the trait. `null` searches `app/Models` if it exists and is autoloaded. See [Models](models.md#which-models-take-part). |
| `header` | `'X-Guest-Token'` | Header that carries the token, for clients that send it. A valid header token takes precedence. An empty or invalid header falls back to a valid cookie and the response stays cookie-only. `null` turns it off. See [Guests](guests.md#how-the-guest-id-travels). |
| `cookie` | `'morpheus_guest'` | Cookie that carries the token, when no valid header token is sent. `null` turns it off. |
| `token_lifetime` | `43200` | Minutes each issued token remains valid, at least one. Applies to header and cookie tokens. |
| `cookie_lifetime` | <code>60&nbsp;*&nbsp;24&nbsp;*&nbsp;30</code> | Minutes the cookie lives after the visitor's last request; 30 days. See [Guests](guests.md#browsers). |
| `identifier` | `null` | A `Morpheus\Contracts\GuestIdentifier` class that replaces the header and cookie. It can wrap `Morpheus\Http\HeaderCookieIdentifier`. See [Customizing](customizing.md#carrying-the-guest-id-another-way). |
| `middleware` | <code>['web',&nbsp;'api']</code> | Middleware groups that identify guests. `[]` to add `Morpheus\Http\Middleware\IdentifyGuest` yourself. See [Customizing](customizing.md#middleware-groups). |
| `guards` | <code>['web',&nbsp;'sanctum',&nbsp;'api']</code> | Guards checked, in order, for a logged-in user. See [Guests](guests.md#logged-in-users). |
| `auto_transfer` | `true` | Transfer the guest when a user logs in on one of the `guards`. See [Transfers](transfers.md#when-transfers-run). |
| `transactions` | `true` | Run each transfer in a transaction on each connection it uses. `false` for databases without transactions, such as a standalone MongoDB. See [Transfers](transfers.md#transactions-and-locks). |
| `lock_store` | `null` | Cache store for the transfer locks. `null` uses the default store. It must support locks, and with several servers be one they share. See [Transfers](transfers.md#locks). |
| `lock_seconds` | `60` | Seconds a transfer lock lasts, at least 1. A transfer that outlives its lock rolls back and fails. |
| `lock_wait_seconds` | `10` | Seconds a transfer waits for another transfer of the same guest or user before it fails. |

The cookie's `path`, `domain`, `secure`, `same_site` and `partitioned` settings come from `config/session.php`.

## Changing options at runtime

`cookie` and `middleware` are read once, when the app boots: the token is excluded from a second layer of cookie encryption and the middleware added to its groups then. The other options are read when Morpheus first needs them in a request or a queued job.

Morpheus's services are built again for each request under Octane and for each job in a queue worker, and the current guest is always read from the request. To vary the other options, set them early in the request or job, before the `IdentifyGuest` middleware runs or the transfer starts. For tenants, see [Multi-tenant apps](customizing.md#multi-tenant-apps).
