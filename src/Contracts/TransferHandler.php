<?php

namespace Morpheus\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Morpheus\Guest;

interface TransferHandler
{
    /**
     * Give the guest's records to the user: set the user ID on, or delete,
     * each record. Runs inside the transfer's transaction, and only when there
     * are records and the transfer isn't a preview.
     *
     * @param  Builder<Model>  $records  The guest's records with no user yet.
     * @param  int|string  $userId  What the model's userIdFor() returns for the user.
     */
    public function handle(Builder $records, Guest $guest, Authenticatable $user, int|string $userId): void;
}
