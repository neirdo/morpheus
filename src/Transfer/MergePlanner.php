<?php

namespace Morpheus\Transfer;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Morpheus\MergeRules;

/**
 * @internal
 *
 * @phpstan-import-type Resolver from MergeRules
 */
final class MergePlanner
{
    /**
     * @param  iterable<array{Model, ?Model}>  $matches
     * @param  array<string, Resolver>  $resolvers
     */
    public static function compute(iterable $matches, string $userIdColumn, int|string $userId, array $resolvers): MergePlan
    {
        $moved = 0;
        $merges = $userRecords = [];

        foreach ($matches as [$guest, $destination]) {
            if ($destination === null) {
                $guest->setAttribute($userIdColumn, $userId);
                $destination = $guest;
                $moved++;
            } else {
                foreach ($resolvers as $field => $resolver) {
                    self::resolveField($field, $resolver, $guest, $destination);
                }
                $merges[] = [$guest, $destination];
            }
            $userRecords[spl_object_id($destination)] = $destination;
        }

        return new MergePlan($moved, $userRecords, $merges);
    }

    /**
     * @param  Resolver  $resolver
     */
    private static function resolveField(string $field, Closure $resolver, Model $guestRecord, Model $userRecord): void
    {
        $guestValue = $guestRecord->getAttribute($field);
        $userValue = $userRecord->getAttribute($field);
        $value = $resolver($guestValue, $userValue, $guestRecord, $userRecord);

        if ($value === $userValue) {
            return;
        }

        if ($value === $guestValue) {
            self::copyStoredValue($field, from: $guestRecord, to: $userRecord);

            return;
        }

        $userRecord->setAttribute($field, $value);
    }

    /**
     * Copied as stored, so the user record doesn't get the guest's value back
     * through an accessor and mutator.
     */
    private static function copyStoredValue(string $field, Model $from, Model $to): void
    {
        $to->setRawAttributes([$field => $from->getAttributes()[$field] ?? null] + $to->getAttributes());
    }
}
