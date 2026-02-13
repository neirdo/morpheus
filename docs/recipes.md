# Recipes

Start with the [model setup](models.md#the-trait). These examples use `Morpheus\Merge` and `Morpheus\TransferRules`.

## Keep cart variants separate

A blue shirt and a red shirt occupy different lines. A second blue shirt adds to the first line.

```php
public function transferRules(TransferRules $rules): void
{
    $rules->uniqueBy(['product_id', 'variant_id'])
        ->merge(['quantity' => Merge::Sum]);
}
```

Include any other fields that make two lines distinct, such as a custom engraving. Check stock and current prices at checkout.

## Preserve unfinished drafts

Use `HasGuestOwnership` on `Draft` with no transfer rules. Two drafts with the same title remain separate. Look up a draft through the current owner before allowing edits.

```php
$draft = Draft::ownedByCurrentOwner()->findOrFail($id);
$draft->update($request->validate(['body' => ['required', 'string']]));
```

## Limit transfers to one tenant

Resolve the tenant before guest identification and authentication. The application must verify that the user can access that tenant. Keep the tenant scope in the [transfer query](rules.md#the-transfer-query), including when you remove a separate user scope.

```php
public function newGuestTransferQuery(): Builder
{
    return static::query()
        ->withoutGlobalScope(UserScope::class)
        ->where('tenant_id', app(CurrentTenant::class)->id);
}
```

Here `Builder` is the Eloquent builder. `CurrentTenant` and `UserScope` are application classes. Assign the tenant on creation and enforce the same restriction on ordinary reads. Include the tenant in database uniqueness constraints. Provide the tenant context in console commands too.

Use separate guest credentials for each tenant. A successful transfer forgets the current credential even if another tenant has records associated with it.

## Share a list with a team

Set `public const USER_ID = 'team_id';` on the list item model. Return the authorized team ID from `userIdFor()` as in [team ownership](models.md#records-owned-by-a-team-or-another-model). Ensure the team is selected before login. Then deduplicate against the team's list.

```php
public function transferRules(TransferRules $rules): void
{
    $rules->uniqueBy('product_id');
}
```

If users must choose which team receives their list after login, disable automatic transfer and call `Morpheus::guest()?->transferTo($user)` after validating their selection. Use the `Morpheus\Facades\Morpheus` facade.

## Continue a mobile cart with Sanctum

Include the Sanctum guard in `guards`. Send an empty `X-Guest-Token` header with the first guest write and store the response token securely. On the first authenticated request, send both the Sanctum bearer token and the current guest token. Morpheus can then [transfer the cart](transfers.md#when-transfers-run).

Replace the guest token whenever the response includes a new one. Clear it on an empty response header and leave it alone when the header is absent. See [mobile clients](guests.md#api-clients-and-mobile-apps).

## Reuse a domain policy

For a reading list, keep the furthest page reached on either device. Reject an invalid page number so the application can investigate the data before retrying.

```php
final class FurthestPage
{
    public function __invoke(int $guestPage, int $userPage): int
    {
        if (min($guestPage, $userPage) < 1) {
            throw new \DomainException('Page numbers start at one.');
        }

        return max($guestPage, $userPage);
    }
}
```

Use a non-null integer column and cast `page` to an integer. The policy runs only when two rows merge. Validate ordinary writes separately. On the reading progress model, register the policy by class name.

```php
public function transferRules(TransferRules $rules): void
{
    $rules->uniqueBy('book_id')->merge(['page' => FurthestPage::class]);
}
```

A preview runs the same policy. Keep it free of writes and other side effects. If the column already enforces a positive value, `Merge::Max` is enough.
