<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Morpheus\Contracts\TransferHandler;
use Morpheus\Guest;

class RecordingHandler implements TransferHandler
{
    /** @var array{Guest, Authenticatable, int|string}|null */
    public ?array $received = null;

    public function handle(Builder $records, Guest $guest, Authenticatable $user, int|string $userId): void
    {
        $this->received = [$guest, $user, $userId];
    }
}
