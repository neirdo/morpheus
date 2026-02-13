<?php

namespace Morpheus\Transfer;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Morpheus\MergeRules;
use Morpheus\TransferCount;
use RuntimeException;

/**
 * Which guest records move to the user and which merge into a record of
 * theirs, worked out before anything is written.
 *
 * @internal
 *
 * @phpstan-import-type Merging from MergeRules
 */
final readonly class MergePlan
{
    /**
     * @param  array<int, Model>  $userRecords
     * @param  list<array{Model, Model}>  $merges  Each duplicate and its destination.
     */
    public function __construct(
        private int $moved,
        private array $userRecords,
        private array $merges,
    ) {}

    public function count(): TransferCount
    {
        return new TransferCount(moved: $this->moved, merged: count($this->merges));
    }

    /**
     * @param  Merging|null  $merging
     */
    public function commit(?Closure $merging): TransferCount
    {
        $this->deleteMergedRecords($merging);
        $this->saveChangedUserRecords();

        return $this->count();
    }

    /**
     * Deleted first, so a unique value can move to the record they merged into.
     *
     * @param  Merging|null  $merging
     */
    private function deleteMergedRecords(?Closure $merging): void
    {
        foreach ($this->merges as [$guestRecord, $userRecord]) {
            if ($merging !== null) {
                $merging($guestRecord, $userRecord);
            }

            if (! $guestRecord->forceDelete()) {
                throw new RuntimeException('Deletion cancelled for ['.$guestRecord::class.'].');
            }
        }
    }

    private function saveChangedUserRecords(): void
    {
        foreach ($this->userRecords as $record) {
            if ($record->isDirty() && ! $record->save()) {
                throw new RuntimeException('Save cancelled for ['.$record::class.'].');
            }
        }
    }
}
