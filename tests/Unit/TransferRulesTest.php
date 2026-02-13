<?php

namespace Morpheus\Tests\Unit;

use Closure;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use Morpheus\HasGuestOwnership;
use Morpheus\Merge;
use Morpheus\Tests\Fixtures\User;
use Morpheus\TransferRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class TransferRulesTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidStrategies(): iterable
    {
        yield 'a string' => ['sum'];
        yield 'a class without __invoke' => [stdClass::class];
    }

    #[DataProvider('invalidStrategies')]
    public function test_a_merge_strategy_must_be_a_case_a_closure_or_an_invokable_class(string $strategy): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The merge strategy for [quantity] must be a Morpheus\\Merge case, a closure or an invokable class; [{$strategy}] is none of these.");

        (new TransferRules)->onePerUser()->merge(['quantity' => $strategy]); // @phpstan-ignore argument.type
    }

    public function test_merge_takes_fields_as_keys(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TransferRules)->onePerUser()->merge([Merge::User]);
    }

    /**
     * @return iterable<string, array{string|list<string>}>
     */
    public static function missingColumns(): iterable
    {
        yield 'no column' => [[]];
        yield 'an empty name' => [''];
    }

    /**
     * @param  string|list<string>  $columns
     */
    #[DataProvider('missingColumns')]
    public function test_unique_by_needs_a_column(string|array $columns): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TransferRules)->uniqueBy($columns);
    }

    public function test_handler_classes_must_implement_the_contract(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TransferRules)->using(Model::class); // @phpstan-ignore argument.type
    }

    /**
     * @return iterable<string, array{Closure(TransferRules): mixed, Closure(TransferRules): mixed}>
     */
    public static function twoStrategies(): iterable
    {
        yield 'uniqueBy then using' => [fn (TransferRules $rules) => $rules->uniqueBy('sku'), fn (TransferRules $rules) => $rules->using(fn () => null)];
        yield 'using then onePerUser' => [fn (TransferRules $rules) => $rules->using(fn () => null), fn (TransferRules $rules) => $rules->onePerUser()];
        yield 'onePerUser then uniqueBy' => [fn (TransferRules $rules) => $rules->onePerUser(), fn (TransferRules $rules) => $rules->uniqueBy('sku')];
    }

    /**
     * @param  Closure(TransferRules): mixed  $first
     * @param  Closure(TransferRules): mixed  $second
     */
    #[DataProvider('twoStrategies')]
    public function test_a_model_takes_one_strategy(Closure $first, Closure $second): void
    {
        $rules = new TransferRules;
        $first($rules);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Call only one of uniqueBy(), onePerUser() or using() per model.');

        $second($rules);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function incomparableColumns(): iterable
    {
        yield 'array cast' => ['options'];
        yield 'collection class cast' => ['tags'];
        yield 'json cast' => ['meta'];
        yield 'object cast' => ['settings'];
        yield 'encrypted cast' => ['secret'];
        yield 'encrypted array cast' => ['codes'];
        yield 'encrypted collection class cast' => ['notes'];
        yield 'JSON path' => ['options->size'];
    }

    #[DataProvider('incomparableColumns')]
    public function test_unique_by_rejects_columns_the_database_cannot_compare(string $column): void
    {
        $model = new class extends Model
        {
            use HasGuestOwnership;

            protected $casts = [
                'options' => 'array',
                'meta' => 'json',
                'settings' => 'object',
                'tags' => AsCollection::class.':'.Collection::class,
                'secret' => 'encrypted',
                'codes' => 'encrypted:array',
                'notes' => AsEncryptedCollection::class,
            ];
        };
        $rules = new TransferRules;
        $rules->uniqueBy(['product_id', $column]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("uniqueBy() can't match JSON or encrypted columns: [{$column}] on [".$model::class.'].');

        $rules->compile($model, new User);
    }
}
