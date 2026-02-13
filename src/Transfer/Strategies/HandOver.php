<?php

namespace Morpheus\Transfer\Strategies;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Morpheus\Contracts\TransferHandler;
use Morpheus\Guest;
use Morpheus\TransferCount;
use Morpheus\TransferRules;

/**
 * The app's handler gives the records to the user.
 *
 * @internal
 *
 * @phpstan-import-type Handler from TransferRules
 */
final readonly class HandOver implements Strategy
{
    /**
     * @param  Handler|class-string<TransferHandler>  $handler
     */
    public function __construct(
        private Closure|string $handler,
    ) {}

    public function transfer(Builder $records, Guest $guest, Authenticatable $user, int|string $userId): TransferCount
    {
        $count = $records->count();

        if ($count > 0) {
            $this->handle($records, $guest, $user, $userId);
        }

        return new TransferCount(handled: $count);
    }

    public function preview(Builder $records, int|string $userId): TransferCount
    {
        return new TransferCount(handled: $records->count());
    }

    /**
     * @param  Builder<Model>  $records
     */
    private function handle(Builder $records, Guest $guest, Authenticatable $user, int|string $userId): void
    {
        if ($this->handler instanceof Closure) {
            ($this->handler)($records, $guest, $user, $userId);
        } else {
            app($this->handler)->handle($records, $guest, $user, $userId);
        }
    }
}
