<?php

namespace Morpheus\Transfer\Strategies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Morpheus\Guest;
use Morpheus\TransferCount;

/**
 * Every guest record goes to the user as it is, in one update.
 *
 * @internal
 */
final readonly class Move implements Strategy
{
    public function __construct(
        private string $userIdColumn,
    ) {}

    public function transfer(Builder $records, Guest $guest, Authenticatable $user, int|string $userId): TransferCount
    {
        return new TransferCount(moved: $records->update([$this->userIdColumn => $userId]));
    }

    public function preview(Builder $records, int|string $userId): TransferCount
    {
        return new TransferCount(moved: $records->count());
    }
}
