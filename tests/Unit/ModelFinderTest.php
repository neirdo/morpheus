<?php

namespace Morpheus\Tests\Unit;

use Composer\Autoload\ClassLoader;
use InvalidArgumentException;
use Morpheus\Tests\Fixtures\Discovery\Nested\Order;
use Morpheus\Tests\Fixtures\Discovery\Plain;
use Morpheus\Tests\Fixtures\Discovery\Wishlist;
use Morpheus\Tests\Fixtures\Inheritance\GiftCard;
use Morpheus\Tests\Fixtures\Inheritance\Product;
use Morpheus\Transfer\ModelFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShopModule\Basket;
use stdClass;

class ModelFinderTest extends TestCase
{
    private const string DISCOVERY = __DIR__.'/../Fixtures/Discovery';

    public function test_it_finds_concrete_models_using_the_trait_in_subdirectories_too(): void
    {
        $this->assertSame([Order::class, Wishlist::class], (new ModelFinder([self::DISCOVERY]))->models());
    }

    public function test_listed_classes_keep_their_place_and_are_not_found_twice(): void
    {
        $this->assertSame([Wishlist::class, Order::class], (new ModelFinder([Wishlist::class, self::DISCOVERY]))->models());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidEntries(): iterable
    {
        yield 'model without the trait' => [Plain::class, 'must be an Eloquent model that uses'];
        yield 'not a model' => [stdClass::class, 'must be an Eloquent model that uses'];
        yield 'missing directory' => [__DIR__.'/missing', 'is neither a directory nor a class'];
    }

    #[DataProvider('invalidEntries')]
    public function test_entries_must_be_models_using_the_trait_or_directories(string $entry, string $error): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($error);

        (new ModelFinder([$entry]))->models();
    }

    public function test_a_subclass_on_its_parents_table_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('['.GiftCard::class.'] extends ['.Product::class.'] and shares its table');

        (new ModelFinder([Product::class, GiftCard::class]))->models();
    }

    public function test_a_directory_outside_the_autoloader_is_rejected(): void
    {
        $directory = sys_get_temp_dir().'/morpheus-'.bin2hex(random_bytes(4));
        mkdir($directory);

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('outside every PSR-4 autoload directory');

            (new ModelFinder([$directory]))->models();
        } finally {
            rmdir($directory);
        }
    }

    public function test_a_directory_is_named_by_the_deepest_psr4_root_holding_it(): void
    {
        $directory = __DIR__.'/../Fixtures/ShopModule';
        $loader = new ClassLoader($directory);
        $loader->addPsr4('ShopModule\\', $directory);
        $loader->register(prepend: true);

        try {
            $this->assertSame([Basket::class], (new ModelFinder([$directory]))->models());
        } finally {
            $loader->unregister();
        }
    }

    public function test_a_directory_is_searched_once_per_process(): void
    {
        $namespace = 'Scanned'.bin2hex(random_bytes(4));
        $directory = sys_get_temp_dir().'/morpheus-'.$namespace;
        mkdir($directory);
        $loader = new ClassLoader($directory);
        $loader->addPsr4("{$namespace}\\", $directory);
        $loader->register();
        $this->writeModel($directory, $namespace, 'First');

        try {
            (new ModelFinder([$directory]))->models();
            $this->writeModel($directory, $namespace, 'Second');

            $this->assertSame(["{$namespace}\\First"], (new ModelFinder([$directory]))->models());
        } finally {
            $loader->unregister();
            array_map(unlink(...), glob("{$directory}/*.php") ?: []);
            rmdir($directory);
        }
    }

    private function writeModel(string $directory, string $namespace, string $class): void
    {
        file_put_contents("{$directory}/{$class}.php", "<?php namespace {$namespace}; class {$class} extends \\Illuminate\\Database\\Eloquent\\Model { use \\Morpheus\\HasGuestOwnership; }");
    }
}
