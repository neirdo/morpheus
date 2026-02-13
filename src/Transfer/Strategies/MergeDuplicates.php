<?php

namespace Morpheus\Transfer\Strategies;

use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Morpheus\Guest;
use Morpheus\MergeRules;
use Morpheus\Transfer\DuplicateMatcher;
use Morpheus\Transfer\MergePlan;
use Morpheus\Transfer\MergePlanner;
use Morpheus\TransferCount;

/**
 * A guest record that duplicates one of the user's merges into it; the rest move.
 *
 * @internal
 *
 * @phpstan-import-type Resolver from MergeRules
 * @phpstan-import-type Merging from MergeRules
 */
final readonly class MergeDuplicates implements Strategy
{
    /**
     * @param  Closure(): Builder<Model>  $newQuery  The model's transfer query.
     * @param  list<string>  $matchColumns  None: every guest record is a duplicate of the user's one record.
     * @param  array<string, Resolver>  $resolvers
     * @param  Merging|null  $merging
     */
    public function __construct(
        private Closure $newQuery,
        private string $userIdColumn,
        private array $matchColumns,
        private array $resolvers,
        private ?Closure $merging,
    ) {}

    public function transfer(Builder $records, Guest $guest, Authenticatable $user, int|string $userId): TransferCount
    {
        return $this->plan($records, $userId)->commit($this->merging);
    }

    public function preview(Builder $records, int|string $userId): TransferCount
    {
        return $this->plan($records, $userId)->count();
    }

    /**
     * @param  Builder<Model>  $records
     */
    private function plan(Builder $records, int|string $userId): MergePlan
    {
        $users = $this->newUserRecordQuery()
            ->where($this->userIdColumn, $userId)
            ->orderBy($records->getModel()->getKeyName());
        $matcher = new DuplicateMatcher(clone $records, $users, $this->matchColumns);

        return MergePlanner::compute(
            matches: $matcher->matches(self::oldestChangeFirst($records->get()->all())),
            userIdColumn: $this->userIdColumn,
            userId: $userId,
            resolvers: $this->resolvers,
        );
    }

    /**
     * Without trashed records even when the transfer query includes them: a
     * guest record merged into a trashed one would be deleted with nothing live left.
     *
     * @return Builder<Model>
     */
    private function newUserRecordQuery(): Builder
    {
        $query = ($this->newQuery)();

        if (! in_array(SoftDeletes::class, class_uses_recursive($query->getModel()), true)) {
            return $query;
        }

        return $query->withoutTrashed(); // @phpstan-ignore method.notFound (SoftDeletes adds it to the model's queries.)
    }

    /**
     * The most recently changed guest record merges last, so it wins. Sorted
     * here because databases disagree on where a null updated_at goes: first.
     *
     * @param  array<int, Model>  $records
     * @return list<Model>
     */
    private static function oldestChangeFirst(array $records): array
    {
        $order = [];
        foreach ($records as $record) {
            $order[spl_object_id($record)] = [self::updatedAt($record), $record->getKey()];
        }

        usort($records, fn (Model $a, Model $b) => $order[spl_object_id($a)] <=> $order[spl_object_id($b)]);

        return $records;
    }

    private static function updatedAt(Model $record): ?DateTimeInterface
    {
        $column = $record->usesTimestamps() ? $record->getUpdatedAtColumn() : null;

        if ($column === null) {
            return null;
        }

        $updatedAt = $record->getAttribute($column);

        return $updatedAt instanceof DateTimeInterface ? $updatedAt : null;
    }
}
