<?php

namespace Morpheus\Ownership;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Morpheus\CurrentVisitor;
use Morpheus\Guest;

/**
 * Kept out of HasGuestOwnership so the trait adds only its public API to models.
 *
 * @internal
 */
final readonly class ModelOwnership
{
    public function __construct(
        private Model $model,
        private CurrentVisitor $visitor,
    ) {}

    public static function of(Model $model): self
    {
        return new self($model, app(CurrentVisitor::class));
    }

    public static function authIdentifierOf(Authenticatable $user): int|string
    {
        $id = $user->getAuthIdentifier();

        if (! is_int($id) && ! is_string($id)) {
            throw new InvalidArgumentException('Only saved users with an integer or string ID can own records.');
        }

        return $id;
    }

    /**
     * The same ID can come back as an integer or a numeric string.
     */
    public static function sameId(mixed $id, mixed $other): bool
    {
        return self::idString($id) === self::idString($other);
    }

    public function assignCurrentOwner(): void
    {
        if ($this->hasOwner()) {
            return;
        }

        $owner = $this->visitor->user() ?? $this->visitor->ensureGuest();

        if ($owner !== null) {
            $this->model->forceFill(Arr::whereNotNull($this->columnsOf($owner)));
        }
    }

    public function isOwnedByCurrentOwner(): bool
    {
        $owner = $this->visitor->owner();

        if ($owner === null) {
            return false;
        }

        foreach ($this->columnsOf($owner) as $column => $id) {
            if (! self::sameId($this->model->getAttribute($column), $id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public function scopeToCurrentOwner(Builder $query): void
    {
        $owner = $this->visitor->owner();

        if ($owner === null) {
            $query->whereKey([]);

            return;
        }

        foreach ($this->columnsOf($owner) as $column => $id) {
            $query->where($column, $id);
        }
    }

    private function hasOwner(): bool
    {
        return $this->model->getAttribute($this->guestIdColumn()) !== null
            || $this->model->getAttribute($this->userIdColumn()) !== null;
    }

    /**
     * @return array<string, int|string|null>
     */
    private function columnsOf(Authenticatable|Guest $owner): array
    {
        if ($owner instanceof Guest) {
            return [$this->guestIdColumn() => $owner->id, $this->userIdColumn() => null];
        }

        return [$this->userIdColumn() => $this->model->userIdFor($owner)];
    }

    private function guestIdColumn(): string
    {
        return $this->model->getGuestIdColumn();
    }

    private function userIdColumn(): string
    {
        return $this->model->getUserIdColumn();
    }

    private static function idString(mixed $id): ?string
    {
        return is_int($id) || is_string($id) ? (string) $id : null;
    }
}
