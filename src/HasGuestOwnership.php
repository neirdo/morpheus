<?php

namespace Morpheus;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Morpheus\Ownership\ModelOwnership;

/**
 * Records belong to the guest who created them until they log in, then to
 * the user. Columns default to guest_id and user_id; override them with
 * GUEST_ID and USER_ID constants.
 *
 * @method static Builder<static> ownedByCurrentOwner()
 * @method static Builder<static> ownedByGuest(Guest $guest)
 * @method static Builder<static> originatedFromGuest(Guest $guest)
 * @method static Builder<static> ownedByUser(Authenticatable|int|string $user)
 * @method static Builder<static> ownedByAnyGuest()
 */
trait HasGuestOwnership
{
    public static function bootHasGuestOwnership(): void
    {
        static::creating(fn (self $model) => ModelOwnership::of($model)->assignCurrentOwner());
    }

    public function initializeHasGuestOwnership(): void
    {
        $this->makeHidden($this->getGuestIdColumn());
    }

    /**
     * Override to deduplicate or merge this model's guest records on transfer.
     */
    public function transferRules(TransferRules $rules): void {}

    /**
     * The query a transfer reads and writes this model's records through.
     * Override to include soft-deleted records, use the write connection, or
     * drop a global scope.
     *
     * @return Builder<static>
     */
    public function newGuestTransferQuery(): Builder
    {
        return static::query();
    }

    public function getGuestIdColumn(): string
    {
        return defined(static::class.'::GUEST_ID') ? static::GUEST_ID : 'guest_id';
    }

    public function getUserIdColumn(): string
    {
        return defined(static::class.'::USER_ID') ? static::USER_ID : 'user_id';
    }

    /**
     * The value the user ID column stores for the user's records: their auth
     * identifier. Override it to store an ID derived from the user, such as
     * their team's or customer record's.
     */
    public function userIdFor(Authenticatable $user): int|string
    {
        return ModelOwnership::authIdentifierOf($user);
    }

    /**
     * Whether the logged-in user, or else the current guest, owns this record.
     */
    public function isOwnedByCurrentOwner(): bool
    {
        return ModelOwnership::of($this)->isOwnedByCurrentOwner();
    }

    /**
     * Records of the logged-in user, or else the current guest's.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function ownedByCurrentOwner(Builder $query): Builder
    {
        ModelOwnership::of($this)->scopeToCurrentOwner($query);

        return $query;
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function ownedByGuest(Builder $query, Guest $guest): Builder
    {
        return $query->where($this->getGuestIdColumn(), $guest->id)->whereNull($this->getUserIdColumn());
    }

    /**
     * Includes records already transferred to a user.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function originatedFromGuest(Builder $query, Guest $guest): Builder
    {
        return $query->where($this->getGuestIdColumn(), $guest->id);
    }

    /**
     * A user's records, by userIdFor() for a user, or by the stored value itself.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function ownedByUser(Builder $query, Authenticatable|int|string $user): Builder
    {
        return $query->where($this->getUserIdColumn(), $user instanceof Authenticatable ? $this->userIdFor($user) : $user);
    }

    /**
     * Records of any guest that haven't been transferred, for pruning abandoned ones.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function ownedByAnyGuest(Builder $query): Builder
    {
        return $query->whereNotNull($this->getGuestIdColumn())->whereNull($this->getUserIdColumn());
    }
}
