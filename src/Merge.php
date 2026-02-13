<?php

namespace Morpheus;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * How a field is resolved when a guest record merges into the user's. Each
 * falls back to the other side's value when its own is null.
 */
enum Merge
{
    case User;
    case Guest;
    case Latest;
    case Sum;
    case Max;
    case Min;

    public function resolve(mixed $guestValue, mixed $userValue, Model $guestRecord, Model $userRecord): mixed
    {
        return match ($this) {
            self::User => $userValue ?? $guestValue,
            self::Guest => $guestValue ?? $userValue,
            self::Latest => self::newerSide($guestRecord, $userRecord)->resolve($guestValue, $userValue, $guestRecord, $userRecord),
            self::Sum => self::combine($guestValue, $userValue, static fn ($a, $b) => $a + $b),
            self::Max => self::combine($guestValue, $userValue, max(...)),
            self::Min => self::combine($guestValue, $userValue, min(...)),
        };
    }

    private static function newerSide(Model $guestRecord, Model $userRecord): self
    {
        return self::updatedAfter($userRecord, $guestRecord) ? self::User : self::Guest;
    }

    private static function combine(mixed $guestValue, mixed $userValue, Closure $combine): mixed
    {
        if ($guestValue === null || $userValue === null) {
            return $guestValue ?? $userValue;
        }

        return $combine($guestValue, $userValue);
    }

    private static function updatedAfter(Model $record, Model $other): bool
    {
        $column = $record->usesTimestamps() ? $record->getUpdatedAtColumn() : null;

        if ($column === null) {
            return false;
        }

        $updated = $record->getAttribute($column);
        $otherUpdated = $other->getAttribute($column);

        return $updated instanceof DateTimeInterface
            && $otherUpdated instanceof DateTimeInterface
            && $updated > $otherUpdated;
    }
}
