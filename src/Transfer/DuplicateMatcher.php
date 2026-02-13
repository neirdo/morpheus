<?php

namespace Morpheus\Transfer;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use RuntimeException;

/** @internal */
final readonly class DuplicateMatcher
{
    /**
     * @param  Builder<Model>  $guests
     * @param  Builder<Model>  $users  Live records of the destination owner.
     * @param  list<string>  $columns
     */
    public function __construct(
        private Builder $guests,
        private Builder $users,
        private array $columns,
    ) {}

    /**
     * @param  list<Model>  $records  Oldest first.
     * @return iterable<array{Model, ?Model}>
     */
    public function matches(array $records): iterable
    {
        $live = array_filter($records, fn (Model $record) => ! self::trashed($record));
        $groups = $destinations = [];

        if ($live !== []) {
            if ($this->columns === []) {
                $destinations[0] = $this->users->first();
            } else {
                [$groups, $destinations] = $this->groups($live);
            }
        }

        foreach ($records as $index => $record) {
            if (! isset($live[$index])) {
                yield [$record, null];

                continue;
            }

            $group = $this->columns === []
                ? 0
                : ($groups[self::key($record->getKey())] ?? throw new RuntimeException('A guest record disappeared.'));
            yield [$record, $destinations[$group] ?? null];
            $destinations[$group] ??= $record;
        }
    }

    /**
     * @param  array<int, Model>  $live
     * @return array{array<int|string, int|string>, array<int|string, Model>}
     */
    private function groups(array $live): array
    {
        $query = $this->guests->toBase();
        $connection = $query->getConnection();
        if (! $connection instanceof Connection || $query->columns !== null || $query->joins !== null) {
            return $this->individualGroups($live);
        }

        $driver = $connection->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql', 'sqlite'], true)
            || ($driver === 'mariadb' && version_compare($connection->getServerVersion(), '10.2', '<'))
            || ($driver === 'mysql' && version_compare($connection->getServerVersion(), '8', '<'))
            || ($driver === 'sqlite' && version_compare($connection->getServerVersion(), '3.25', '<'))) {
            return $this->individualGroups($live);
        }

        $model = $this->guests->getModel();
        $key = $model->getKeyName();
        $user = (clone $this->users)->select($model->getQualifiedKeyName())->limit(1);
        foreach ($this->columns as $column) {
            $outer = 'morpheus_guest.'.$column;
            $inner = $model->qualifyColumn($column);
            $user->where(fn (Builder $match) => $match->whereColumn($inner, $outer)
                ->orWhere(fn (Builder $nulls) => $nulls->whereNull($inner)->whereNull($outer)));
        }

        // Rank the guest rows using the database's own collation. The correlated
        // lookup returns at most one user key, even for a non-unique match.
        $matches = $connection->query()->fromSub($query, 'morpheus_guest')
            ->select("morpheus_guest.$key as guest_key")
            ->addSelect(new GuestGroup($this->columns))
            ->selectSub($user->toBase(), 'user_key');
        if ($query->useWritePdo) {
            $matches->useWritePdo();
        }

        $groups = $keys = [];
        foreach ($matches->get() as $row) {
            $group = self::key($row->guest_group);
            $groups[self::key($row->guest_key)] = $group;
            if ($row->user_key !== null) {
                $keys[$group] = self::key($row->user_key);
            }
        }

        return [$groups, $this->destinations($keys)];
    }

    /**
     * @param  array<int|string, int|string>  $keys
     * @return array<int|string, Model>
     */
    private function destinations(array $keys): array
    {
        $records = $destinations = [];
        foreach (array_chunk(array_unique($keys), 500) as $batch) {
            foreach ((clone $this->users)->whereKey($batch)->get() as $record) {
                $records[self::key($record->getKey())] = $record;
            }
        }

        foreach ($keys as $group => $key) {
            $destinations[$group] = $records[$key] ?? throw new RuntimeException('A merge destination disappeared.');
        }

        return $destinations;
    }

    /**
     * For databases without window functions and transfer queries with custom projections.
     *
     * @param  array<int, Model>  $live
     * @return array{array<int|string, int|string>, array<int|string, Model>}
     */
    private function individualGroups(array $live): array
    {
        $groups = $destinations = [];
        foreach ($live as $record) {
            $guest = clone $this->guests;
            $user = clone $this->users;
            foreach ($this->columns as $column) {
                $value = $record->getRawOriginal($column);
                $guest->where($column, $value);
                $user->where($column, $value);
            }

            $group = self::key($guest->orderBy($record->getKeyName())->firstOrFail()->getKey());
            $groups[self::key($record->getKey())] = $group;
            if (! isset($destinations[$group]) && ($destination = $user->first()) !== null) {
                $destinations[$group] = $destination;
            }
        }

        return [$groups, $destinations];
    }

    private static function trashed(Model $record): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($record), true)
            && $record->trashed(); // @phpstan-ignore method.notFound (SoftDeletes adds it.)
    }

    private static function key(mixed $key): int|string
    {
        if (! is_int($key) && ! is_string($key)) {
            throw new LogicException('Expected an integer or string merge key.');
        }

        return $key;
    }
}
