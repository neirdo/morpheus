<?php

namespace Morpheus;

use Closure;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Casts\AsEnumArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Casts\AsFluent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Morpheus\Transfer\Strategies\MergeDuplicates;

/**
 * How a duplicate guest record is merged into the user's record.
 *
 * @phpstan-type Resolver Closure(mixed, mixed, Model, Model): mixed
 * @phpstan-type Merging Closure(Model, Model): void
 */
final class MergeRules
{
    private const array JSON_CASTS = ['array', 'json', 'json:unicode', 'object', 'collection'];

    private const array JSON_CAST_CLASSES = [
        AsArrayObject::class,
        AsCollection::class,
        AsEncryptedArrayObject::class,
        AsEncryptedCollection::class,
        AsEnumArrayObject::class,
        AsEnumCollection::class,
        AsFluent::class,
    ];

    /** @var array<string, Resolver> */
    private array $resolvers = [];

    /** @var Merging|null */
    private ?Closure $merging = null;

    /**
     * @internal
     *
     * @param  list<string>  $uniqueColumns  None: every guest record is a duplicate of the user's one record.
     */
    public function __construct(
        private readonly array $uniqueColumns,
    ) {}

    /**
     * How each field is resolved. Fields left out keep the user's value.
     *
     * @param  array<string, Merge|Closure|class-string>  $fields  Field => a Merge case, a closure or an invokable class.
     */
    public function merge(array $fields): self
    {
        foreach ($fields as $field => $strategy) {
            if (! is_string($field)) { // @phpstan-ignore function.alreadyNarrowedType (A list's keys would be taken as fields named 0, 1, and so on.)
                throw new InvalidArgumentException("merge() takes field => strategy pairs, such as ['phone' => Merge::User].");
            }

            $this->resolvers[$field] = self::resolverFor($field, $strategy);
        }

        return $this;
    }

    /**
     * Runs for each duplicate inside the transfer's transaction, once its
     * fields are merged and just before it's deleted, with the record it
     * merged into: move its child records there, for example. Never runs in
     * a preview.
     *
     * @param  Merging  $callback  Receives the duplicate, then the record it merged into.
     */
    public function merging(Closure $callback): self
    {
        $this->merging = $callback;

        return $this;
    }

    /**
     * @internal
     */
    public function compile(Model $model): MergeDuplicates
    {
        return new MergeDuplicates(
            newQuery: $model->newGuestTransferQuery(...),
            userIdColumn: $model->getUserIdColumn(),
            matchColumns: $this->matchColumns($model),
            resolvers: $this->resolvers,
            merging: $this->merging,
        );
    }

    /**
     * @return list<string>
     */
    private function matchColumns(Model $model): array
    {
        $columns = array_values(array_diff($this->uniqueColumns, [$model->getUserIdColumn()]));

        if ($this->uniqueColumns !== [] && $columns === []) {
            throw new InvalidArgumentException('uniqueBy() for ['.$model::class.'] needs a column besides the user ID column.');
        }

        $incomparable = array_filter($columns, fn (string $column) => self::isIncomparable($model, $column));

        if ($incomparable !== []) {
            throw new InvalidArgumentException(sprintf(
                "uniqueBy() can't match JSON or encrypted columns: [%s] on [%s].",
                implode(', ', $incomparable),
                $model::class,
            ));
        }

        return $columns;
    }

    /**
     * JSON can't be compared as stored, and encryption stores the same value differently each time.
     */
    private static function isIncomparable(Model $model, string $column): bool
    {
        $cast = $model->getCasts()[$column] ?? null;

        return str_contains($column, '->')
            || $model->hasCast($column, self::JSON_CASTS)
            || (is_string($cast) && (
                str_starts_with(strtolower($cast), 'encrypted')
                || in_array(Str::before($cast, ':'), self::JSON_CAST_CLASSES, true)
            ));
    }

    /**
     * @param  Merge|Closure|class-string  $strategy
     * @return Resolver
     */
    private static function resolverFor(string $field, Merge|Closure|string $strategy): Closure
    {
        return match (true) {
            $strategy instanceof Merge => $strategy->resolve(...),
            $strategy instanceof Closure => $strategy,
            default => self::invokable($field, $strategy),
        };
    }

    /**
     * @return Resolver
     */
    private static function invokable(string $field, string $class): Closure
    {
        if (! method_exists($class, '__invoke')) {
            throw new InvalidArgumentException(sprintf(
                'The merge strategy for [%s] must be a %s case, a closure or an invokable class; [%s] is none of these.',
                $field,
                Merge::class,
                $class,
            ));
        }

        return static fn (mixed ...$arguments) => app($class)(...$arguments);
    }
}
