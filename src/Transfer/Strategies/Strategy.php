<?php

namespace Morpheus\Transfer\Strategies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Morpheus\Guest;
use Morpheus\TransferCount;

/**
 * How one model's guest records join the user's.
 *
 * @internal
 */
interface Strategy
{
    /**
     * @param  Builder<Model>  $records  The guest's records with no user yet.
     */
    public function transfer(Builder $records, Guest $guest, Authenticatable $user, int|string $userId): TransferCount;

    /**
     * @param  Builder<Model>  $records  The guest's records with no user yet.
     */
    public function preview(Builder $records, int|string $userId): TransferCount;
}
