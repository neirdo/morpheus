<?php

namespace Morpheus\Transfer;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Morpheus\Guest;
use Morpheus\Transfer\Strategies\Strategy;
use Morpheus\TransferCount;

/**
 * One model’s rules and the destination they apply to.
 *
 * @internal
 */
final readonly class ModelTransfer
{
    /**
     * @param  class-string<Model>  $model
     * @param  Closure(): Builder<Model>  $newQuery
     */
    public function __construct(
        public string $model,
        public ?string $connection,
        private Closure $newQuery,
        private string $guestIdColumn,
        private string $userIdColumn,
        private Authenticatable $user,
        public int|string $userId,
        private Strategy $strategy,
    ) {}

    public function transfer(Guest $guest): TransferCount
    {
        return $this->strategy->transfer($this->guestRecordsOf($guest), $guest, $this->user, $this->userId);
    }

    public function preview(Guest $guest): TransferCount
    {
        return $this->strategy->preview($this->guestRecordsOf($guest), $this->userId);
    }

    /**
     * @return Builder<Model>
     */
    private function guestRecordsOf(Guest $guest): Builder
    {
        return ($this->newQuery)()->where($this->guestIdColumn, $guest->id)->whereNull($this->userIdColumn);
    }
}
