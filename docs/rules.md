# Transfer rules

A model's rules say how its guest records join the user's records during a [transfer](transfers.md). Declare them on the model:

```php
use Illuminate\Database\Eloquent\Model;
use Morpheus\HasGuestOwnership;
use Morpheus\Merge;
use Morpheus\TransferRules;

class CartItem extends Model
{
    use HasGuestOwnership;

    public function transferRules(TransferRules $rules): void
    {
        $rules->uniqueBy('product_id')->merge(['quantity' => Merge::Sum]);
    }
}
```

A model takes one of `uniqueBy()`, `onePerUser()` or `using()`. Calling a second one throws a `LogicException`.

## No rules: move

Without rules, the guest's records are moved: they get the user's ID in one update query per model. That suits records that are unique by nature, such as drafts or uploads.

## `uniqueBy()`: merge duplicates

```php
$rules->uniqueBy('product_id');
$rules->uniqueBy(['product_id', 'size']);
```

A guest record with the same values in these columns as a record of the user is a duplicate. It is [merged](#merge-combine-fields) into the user's record and deleted; the other guest records are moved. Two guest records that duplicate each other end up as one record as well.

The database compares the stored values, so the column's [collation](databases.md#matching-duplicates) decides what counts as equal. Null matches null, but not `0` or `''`. The user ID column is left out of the comparison, since only the user's records are compared.

`uniqueBy()` throws an `InvalidArgumentException` for columns it can't compare:

- an empty list or an empty column name, or no column besides the user ID column;
- a JSON path, such as `'options->size'`;
- a column cast to JSON (`array`, `json`, `object`, `collection`, `AsArrayObject`, `AsCollection` and the like), because JSON can't be compared as stored;
- a column with an `encrypted` cast, because encryption stores the same value differently each time.

With `SoftDeletes`, only records that aren't trashed take part in merging; see [Soft deletes](#model-events-and-soft-deletes).

## `onePerUser()`: merge everything

```php
$rules->onePerUser();
```

The user keeps a single record, and every guest record is merged into it. That suits data such as a saved profile or settings. When the model [stores a team's ID](models.md#records-owned-by-a-team-or-another-model), it is one record per team.

## `merge()`: combine fields

`uniqueBy()` and `onePerUser()` return a `Morpheus\MergeRules`, whose `merge()` says how each field is resolved before a duplicate is deleted. It takes field => strategy pairs:

```php
use Illuminate\Database\Eloquent\Model;
use Morpheus\HasGuestOwnership;
use Morpheus\Merge;

public function transferRules(TransferRules $rules): void
{
    $rules->onePerUser()->merge([
        'phone' => Merge::User,
        'timezone' => Merge::Guest,
        'points' => Merge::Sum,
        'last_seen_at' => Merge::Max,
    ]);
}
```

Fields you don't list keep the value of the record merged into, even when it is null. A list without field names, such as `['phone']`, throws an `InvalidArgumentException`.

### Merge strategies

The `Morpheus\Merge` enum holds the built-in strategies.

In the table, the user's value is the value of the record merged into. That is usually the user's record, but can be a guest record kept earlier in the same transfer.

| Strategy | Result |
| --- | --- |
| `Merge::User` | The user's value, or the guest's if the user's is null |
| `Merge::Guest` | The guest's value, or the user's if the guest's is null |
| `Merge::Latest` | The value from the more recently updated record, or the other value if that one is null. The guest's value on a tie, or when either record has no `updated_at`. |
| `Merge::Sum` | Both added; a null is skipped |
| `Merge::Max`,&nbsp;`Merge::Min` | The larger or the smaller; a null is skipped |

On booleans, `Merge::Max` works as OR and `Merge::Min` as AND.

A strategy can also be a closure or the name of an invokable class, which is resolved from the container. It receives the guest's value, the user's value, the guest record and the record merged into:

```php
$rules->uniqueBy('product_id')->merge([
    'quantity' => fn ($guestValue, $userValue) => min(20, $guestValue + $userValue),
    'note' => PreferLongerText::class,
]);
```

```php
use Illuminate\Database\Eloquent\Model;

class PreferLongerText
{
    public function __invoke(
        ?string $guestValue,
        ?string $userValue,
        Model $guestRecord,
        Model $userRecord,
    ): ?string {
        return strlen($guestValue ?? '') > strlen($userValue ?? '')
            ? $guestValue
            : $userValue;
    }
}
```

For a reusable policy, inject application dependencies into the constructor. The container resolves the class each time the field is merged. A policy that loads related data should avoid a query per invocation, especially for large carts.

A string that isn't the name of a class with an `__invoke()` method throws an `InvalidArgumentException`.

Strategies also run in a [preview](transfers.md#previewing), so they must only compute a value, not write anything. They read values through casts and accessors. A result identical to the user's value leaves the field as it is, and a result identical to the guest's value copies the guest's raw database value. Any other result is set through the model, with its casts and mutators.

## Which record is kept

Guest records are processed least recently updated first. A record whose `updated_at` is null comes first, and records with the same time, or without timestamps, go by primary key. The order is the same on every database.

Each guest record is merged into the first match, by primary key, among the user's records and the guest records already moved in this transfer. If nothing matches, the record is moved.

So when the user has no matching record, the least recently updated guest record is kept, and the newer ones are merged into it. Because merges run oldest first, `Merge::Guest` ends with the newest guest value that isn't null.

## `merging()`: child records

A duplicate is deleted with `forceDelete()`, and a foreign key with `cascadeOnDelete()` deletes its child records with it. A cart whose lines are in their own table loses the guest's lines that way. Move them first:

```php
$rules->onePerUser()->merging(function (Cart $guestCart, Cart $userCart) {
    $guestCart->lines()->update(['cart_id' => $userCart->id]);
});
```

The callback runs for each duplicate, inside the transfer's transaction, once its fields are merged and just before it is deleted. It receives the duplicate and the record it was merged into, and never runs in a preview. The destination already contains the combined field values from all its duplicates. Check any writes you perform here and throw on failure. You can chain `merging()` and `merge()` in either order. Records that are moved keep their child records without it.

## `using()`: hand the records over yourself

For anything the rules above can't express, take over the model with a closure or a class that implements `Morpheus\Contracts\TransferHandler`. It receives a query for the guest's records that have no user yet, the guest, the user, and the user ID to store, which is what the model's [`userIdFor()`](models.md#records-owned-by-a-team-or-another-model) returns. For example, this closure discards a guest’s temporary selections. A closure may omit unused trailing parameters.

```php
use Illuminate\Database\Eloquent\Builder;

$rules->using(function (Builder $records): void {
    $records->delete();
});
```

For more complex rules, Laravel resolves handler classes from the container. This example keeps cart items whose products are in stock. Check the result of each model write and throw if an observer cancels it so the transaction can roll back.

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Morpheus\Contracts\TransferHandler;
use Morpheus\Guest;

class TransferAvailableItems implements TransferHandler
{
    public function handle(
        Builder $records,
        Guest $guest,
        Authenticatable $user,
        int|string $userId,
    ): void {
        foreach ($records->with('product')->get() as $item) {
            $saved = $item->product?->inStock()
                ? $item->forceFill(['user_id' => $userId])->save()
                : $item->delete();

            if (! $saved) {
                throw new \RuntimeException('Cart item transfer cancelled.');
            }
        }
    }
}
```

Register the handler inside `transferRules()`.

```php
$rules->using(TransferAvailableItems::class);
```

A class that doesn't implement `TransferHandler` throws an `InvalidArgumentException`. The handler runs inside the transfer's transaction, only when the guest has records, and never in a [preview](transfers.md#previewing). Set the user ID on, or delete, every record you're given, so a second transfer finds nothing left. The report counts the records as handled.

## The transfer query

A transfer reads and writes a model's records through `newGuestTransferQuery()`, which returns `static::query()` by default. The model's global scopes apply, so records a scope hides stay with the guest. Override the method to change that:

```php
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;

class Draft extends Model
{
    use HasGuestOwnership, SoftDeletes;

    public function newGuestTransferQuery(): Builder
    {
        return static::withTrashed();
    }
}
```

A global scope that limits a model to the logged-in user's records hides every guest record, whose user ID is null, so nothing would be transferred. Drop it in the transfer query:

```php
public function newGuestTransferQuery(): Builder
{
    return static::withoutGlobalScope(OwnedByCurrentUser::class);
}
```

The same query looks up the user's records to merge into, without trashed ones, and is where to call `useWritePdo()` when you use [read replicas](databases.md#read-replicas).

## Model events and soft deletes

- Without rules, moved records are updated in one query, so model events don't fire.
- With `uniqueBy()` or `onePerUser()`, records are saved and deleted one by one, so model events fire for both moved and merged records.
- If an observer cancels a save or deletion, the transfer fails. With transactions enabled, earlier changes on that connection roll back and you can retry the transfer. With [transactions disabled](databases.md#mongodb), earlier deletions and updates can persist.
- Merged records are deleted with `forceDelete()`, so with `SoftDeletes` they don't stay behind to be merged again.
- A guest record is never merged into a trashed record of the user, which would leave nothing live. It is moved instead.
- Soft-deleted guest records stay with the guest unless the [transfer query](#the-transfer-query) includes them. If it does, they are moved as they are, never merged.

### Unique indexes and soft deletes

Because a guest record is moved next to a trashed duplicate of the user, a unique index over the user ID and the `uniqueBy()` columns must leave trashed rows out. Otherwise the transfer fails, and the guest keeps the records until the next try.

On PostgreSQL and SQLite, use a partial index:

```php
DB::statement('
    CREATE UNIQUE INDEX cart_items_user_product
    ON cart_items (user_id, product_id)
    WHERE deleted_at IS NULL
');
```

MySQL and MariaDB have no partial indexes. Add a generated column that is 1 for live rows and null for trashed ones, and put it in the index. Nulls never clash in a unique index, so trashed rows don't either:

```php
$table->boolean('alive')->nullable()->storedAs('IF(deleted_at IS NULL, 1, NULL)');
$table->unique(['user_id', 'product_id', 'alive']);
```
