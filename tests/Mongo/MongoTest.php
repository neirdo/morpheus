<?php

namespace Morpheus\Tests\Mongo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\MongoDBServiceProvider;
use MongoDB\Model\IndexInfo;
use Morpheus\Guest;
use Morpheus\Merge;
use Morpheus\Tests\TestCase;
use Morpheus\TransferRules;
use RuntimeException;

/**
 * Needs mongodb/laravel-mongodb and a MORPHEUS_TEST_MONGODB_URI pointing at a replica set;
 * run with --testsuite mongodb. Users stay in the SQL database.
 */
class MongoTest extends TestCase
{
    protected function setUp(): void
    {
        if (! class_exists(MongoDBServiceProvider::class) || ! env('MORPHEUS_TEST_MONGODB_URI')) {
            $this->markTestSkipped('MongoDB is not configured.');
        }

        parent::setUp();

        $database = DB::connection('mongodb')->getDatabase();
        $this->assertSame('morpheus_test', $database->getDatabaseName());
        $database->drop();
        $database->createCollection('cart_items');
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), MongoDBServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.connections.mongodb', [
            'driver' => 'mongodb',
            'dsn' => env('MORPHEUS_TEST_MONGODB_URI'),
            'database' => 'morpheus_test',
        ]);
        $app['config']->set('morpheus.models', [MongoCartItem::class]);
    }

    public function test_records_are_moved(): void
    {
        $user = $this->user();
        MongoCartItem::create(['guest_id' => self::GUEST, 'product_id' => 1]);
        MongoCartItem::create(['guest_id' => self::GUEST, 'user_id' => 999, 'product_id' => 2]);

        $report = $this->transfer($user);

        $this->assertSame(1, $report->moved());
        $this->assertSame([1], MongoCartItem::ownedByUser($user)->pluck('product_id')->all());
    }

    public function test_duplicates_are_merged(): void
    {
        $user = $this->user();
        $this->rules(MongoCartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('product_id')->merge(['quantity' => Merge::Sum]));
        MongoCartItem::create(['user_id' => $user->id, 'product_id' => 1, 'quantity' => 2]);
        MongoCartItem::create(['guest_id' => self::GUEST, 'product_id' => 1, 'quantity' => 3]);
        MongoCartItem::create(['guest_id' => self::GUEST, 'product_id' => 2, 'quantity' => 1]);
        MongoCartItem::create(['guest_id' => self::GUEST, 'product_id' => 2, 'quantity' => 4]);

        $report = $this->transfer($user);

        $this->assertSame([1, 2], [$report->moved(), $report->merged()]);
        $this->assertEquals([1 => 5, 2 => 5], MongoCartItem::ownedByUser($user)->pluck('quantity', 'product_id')->all());
        $this->assertSame(2, MongoCartItem::count());
    }

    public function test_a_guests_records_are_tagged_scoped_and_owned(): void
    {
        $this->assertSame([], MongoCartItem::ownedByCurrentOwner()->get()->all());
        $this->visitAsGuest(Guest::from(self::GUEST));
        $item = MongoCartItem::create(['product_id' => 1]);
        MongoCartItem::create(['guest_id' => self::OTHER_GUEST, 'product_id' => 2]);

        $this->assertSame(self::GUEST, $item->guest_id);
        $this->assertSame([1], MongoCartItem::ownedByCurrentOwner()->pluck('product_id')->all());
        $this->assertTrue($item->isOwnedByCurrentOwner());
        $this->assertSame([1, 2], MongoCartItem::ownedByAnyGuest()->orderBy('product_id')->pluck('product_id')->all());
    }

    public function test_one_per_user_merges_every_guest_record_and_a_preview_counts_it(): void
    {
        $user = $this->user();
        $this->rules(MongoCartItem::class, fn (TransferRules $rules) => $rules->onePerUser()->merge(['quantity' => Merge::Sum]));
        MongoCartItem::create(['guest_id' => self::GUEST, 'product_id' => 1, 'quantity' => 2]);
        MongoCartItem::create(['guest_id' => self::GUEST, 'product_id' => 2, 'quantity' => 3]);

        $preview = Guest::from(self::GUEST)->previewTransferTo($user);
        $report = $this->transfer($user);

        $this->assertSame([[1, 1], [1, 1]], [[$preview->moved(), $preview->merged()], [$report->moved(), $report->merged()]]);
        $this->assertSame([5], MongoCartItem::ownedByUser($user)->pluck('quantity')->all());
    }

    public function test_a_failure_rolls_back_on_a_replica_set(): void
    {
        $user = $this->user();
        $this->rules(MongoCartItem::class, fn (TransferRules $rules) => $rules->using(function ($records) use ($user) {
            $records->update(['user_id' => $user->id]);

            throw new RuntimeException('Boom');
        }));
        MongoCartItem::create(['guest_id' => self::GUEST, 'product_id' => 1]);

        rescue(fn () => $this->transfer($user), report: false);

        $this->assertNull(MongoCartItem::sole()->user_id);
    }

    public function test_without_transactions_a_transfer_moves_the_records(): void
    {
        config(['morpheus.transactions' => false]);
        $user = $this->user();
        MongoCartItem::create(['guest_id' => self::GUEST, 'product_id' => 1]);

        $this->assertSame(1, $this->transfer($user)->moved());
    }

    public function test_the_blueprint_macros_do_nothing_on_mongodb(): void
    {
        Schema::connection('mongodb')->create('wishlists', fn ($table) => $table->guestId());
        $indexes = iterator_to_array(DB::connection('mongodb')->getDatabase()->selectCollection('wishlists')->listIndexes());

        $this->assertSame(['_id_'], array_map(fn (IndexInfo $index) => $index->getName(), $indexes));

        Schema::connection('mongodb')->table('wishlists', fn ($table) => $table->dropGuestId());
    }
}
