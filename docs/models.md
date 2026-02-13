# Models

## Columns

Each table needs a nullable user ID column and a guest ID column:

```php
$table->foreignId('user_id')->nullable()->constrained();
$table->guestId(); // a nullable, indexed guest_id string
```

If your users have UUID or ULID keys, use `foreignUuid('user_id')` or `foreignUlid('user_id')` instead of `foreignId('user_id')`.

To remove the guest ID column in a `down()` method, use `$table->dropGuestId()`. Both macros take a column name: `$table->guestId('visitor_id')`. On MongoDB they do nothing; see [Databases](databases.md#mongodb).

## The trait

```php
use Illuminate\Database\Eloquent\Model;
use Morpheus\HasGuestOwnership;

class CartItem extends Model
{
    use HasGuestOwnership;
}
```

When a record is created and neither `guest_id` nor `user_id` is set, the trait fills one in:

- for a logged-in user (see [Guests](guests.md#logged-in-users)), `user_id` gets the user's ID, or what [`userIdFor()`](#records-owned-by-a-team-or-another-model) returns;
- for a guest, `guest_id` gets the guest ID, and the guest is created if needed;
- outside the `IdentifyGuest` middleware, or under [`WithoutGuests`](customizing.md#admin-panels-and-webhooks), a visitor who isn't logged in gets neither.

Values you set yourself are kept. The trait fills the columns with `forceFill()` in a `creating` model event, so they don't need to be in `$fillable`.

The trait also hides `guest_id` from `toArray()` and JSON, to keep internal identifiers private. It adds the scopes below, and lets the model declare [transfer rules](rules.md) and its [transfer query](rules.md#the-transfer-query).

### Writes the trait doesn't see

The trait works through the `creating` event, so writes that fire no model events aren't tagged: `saveQuietly()`, `Model::withoutEvents()`, and query-builder writes such as `insert()` and `upsert()`. Set the columns yourself for those:

```php
use Morpheus\Facades\Morpheus;

$user = Morpheus::user();
$owner = $user
    ? ['user_id' => (new CartItem)->userIdFor($user)]
    : ['guest_id' => Morpheus::ensureGuest()?->id];

CartItem::insert([
    [...$owner, 'product_id' => 7, 'quantity' => 2],
    [...$owner, 'product_id' => 9, 'quantity' => 1],
]);
```

A queued job has no current guest, so a record it creates for a guest gets no guest ID. Pass the guest ID to the job and set it:

```php
public function __construct(public string $guestId, public string $query) {}

public function handle(): void
{
    SavedSearch::forceCreate(['guest_id' => $this->guestId, 'query' => $this->query]);
}
```

### Other column names

Declare `GUEST_ID` and `USER_ID` constants, the way `SoftDeletes` reads `DELETED_AT`:

```php
class Note extends Model
{
    use HasGuestOwnership;

    public const GUEST_ID = 'visitor_id';
    public const USER_ID = 'account_id';
}
```

`getGuestIdColumn()` and `getUserIdColumn()` return the columns in use. The scopes, the transfer and the hidden attribute all follow them.

### Records owned by a team or another model

By default, the user ID column stores the logged-in user's auth identifier. When records belong to something the user has, such as their team or their row in `customers`, override `userIdFor()` and point `USER_ID` at its column:

```php
use Illuminate\Contracts\Auth\Authenticatable;

class Project extends Model
{
    use HasGuestOwnership;

    public const USER_ID = 'team_id';

    public function userIdFor(Authenticatable $user): int|string
    {
        return $user->current_team_id;
    }
}
```

Everything that reads or writes the column goes through it: the trait when a logged-in user creates a record, `ownedByCurrentOwner()`, `isOwnedByCurrentOwner()`, `ownedByUser($user)`, transfers, previews and the [command](transfers.md#the-command). A guest's projects go to the team of the user who logs in, and the user then sees the team's projects. `ownedByUser(7)` takes the ID as stored.

The ID must exist when the user logs in, so create the team or customer before the login. It must also stay the same for a user during a request. The [report](transfers.md#the-report) and `TransferFailed` still hold the user's auth identifier, and a [`using()` handler](rules.md#using-hand-the-records-over-yourself) receives both.

Transfers to members of one team wait for each other, since they write to the same records.

To use one rule for every model, put the override and the constant in a trait of your own that uses `HasGuestOwnership`.

## Which models take part

By default, every model in `app/Models` that uses the trait takes part in transfers, the way `model:prune` finds prunable models. Subdirectories are searched, and abstract classes are skipped.

If `app/Models` doesn't exist or isn't in your Composer PSR-4 autoload, no model takes part until you list them in the `models` option. An explicit list replaces discovery in `app/Models`. Include that directory to keep its models alongside other directories and individual classes. A directory must be inside one mapped in your PSR-4 autoload, so Morpheus can tell the class names:

```php
// config/morpheus.php
'models' => [
    app_path('Models'),
    app_path('Domain'),
    base_path('Modules/Shop/app/Models'),
    \App\Support\Wishlist::class,
],
```

Morpheus caches discovery results for the same configuration within a request or long-running worker. Under Octane or a queue worker, restart the workers to pick up a new model, as you would for any code change.

Each of these throws an `InvalidArgumentException` when a transfer or preview starts:

- a string that names neither a class nor an existing directory;
- a directory outside every PSR-4 autoload directory;
- a class that isn't an Eloquent model using the trait;
- a model and its subclass on the same table, as with single-table inheritance. Their rules would clash, so list only one of them.

## Querying

```php
CartItem::ownedByCurrentOwner()->get();       // the user's, else the current guest's
CartItem::ownedByGuest($guest)->get();        // still owned by this guest
CartItem::originatedFromGuest($guest)->get(); // includes transferred records
CartItem::ownedByUser($user)->get();          // a user model or a stored user ID
CartItem::ownedByAnyGuest()->get();           // records with a guest ID and no user
```

`ownedByCurrentOwner()` selects the signed-in user’s records first. For a signed-out visitor it selects only unclaimed records belonging to the current guest. Without either identity, it returns no rows. It can be used in [route bindings](customizing.md#middleware-groups).

Both guest-specific scopes take a `Guest`. For a stored guest ID, pass `Guest::from($guestId)`. Use `ownedByGuest()` for guest cleanup. Use `originatedFromGuest()` for historical lookups only. It matches the stored guest ID even after transfer, so it cannot authorize access. It excludes records whose guest ID you have cleared and deleted duplicates.

## Authorization

Route model binding doesn't check who owns a record. `isOwnedByCurrentOwner()` tells whether the current visitor owns one: the logged-in user, or else the current guest if the record has no user. Use it in a policy, and make the user parameter nullable so Laravel also asks the policy about guests:

```php
class CartItemPolicy
{
    public function update(?User $user, CartItem $item): bool
    {
        return $item->isOwnedByCurrentOwner();
    }
}
```

## Abandoned guest records

Records of guests who never log in stay in your tables. Laravel's `Prunable` can delete them:

```php
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Prunable;

class CartItem extends Model
{
    use HasGuestOwnership, Prunable;

    public function prunable(): Builder
    {
        return static::query()
            ->ownedByAnyGuest()
            ->where('updated_at', '<', now()->subDays(30));
    }
}
```

Then schedule `model:prune`.

Choose the period for your data. A guest who visits regularly may still have old records. Use a last-visit timestamp if you want to measure inactivity instead of the age of a record.

## Uninstalling

1. Delete the records guests still own, for example with `ownedByAnyGuest()`, or decide what to do with them: they have no user ID.
2. Remove the `HasGuestOwnership` trait from your models, and the `WithoutGuests` and `IdentifyGuest` middleware from your routes if you added them.
3. Drop the guest ID columns in a migration with `$table->dropGuestId()`, and run it before removing the package, which defines the macro. Older migrations that call `$table->guestId()` fail without the package; replace the call with `$table->string('guest_id')->nullable()->index()` if you run them again.
4. Delete `config/morpheus.php` if you published it, and run `composer remove neirdo/morpheus`.

Browsers keep the `morpheus_guest` cookie until it expires, `cookie_lifetime` after their last visit. Nothing reads it anymore.
