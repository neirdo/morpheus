<?php

namespace Morpheus\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Morpheus\Guest;
use Morpheus\Merge;
use Morpheus\Tests\Fixtures\Cart;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\Fixtures\Draft;
use Morpheus\Tests\Fixtures\DraftWithTrashed;
use Morpheus\Tests\Fixtures\Profile;
use Morpheus\Tests\Fixtures\ValidGuestTimezone;
use Morpheus\Tests\TestCase;
use Morpheus\TransferRules;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

class MergeTest extends TestCase
{
    public function test_unique_by_keeps_the_users_records_and_merges_guest_duplicates_into_them(): void
    {
        $user = $this->user();
        $other = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('product_id')->merge(['quantity' => Merge::Sum]));

        $owned = CartItem::create(['user_id' => $user->id, 'product_id' => 1, 'quantity' => 2]);
        $othersItem = CartItem::create(['user_id' => $other->id, 'product_id' => 2, 'quantity' => 7]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 1, 'quantity' => 3]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 2, 'quantity' => 1]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 2, 'quantity' => 4]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => null, 'quantity' => 1]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => null, 'quantity' => 1]);

        $report = $this->transfer($user);

        $this->assertSame([1 => 5, 2 => 5, '' => 2], CartItem::ownedByUser($user)->orderBy('id')->pluck('quantity', 'product_id')->all());
        $this->assertSame($owned->id, CartItem::ownedByUser($user)->where('product_id', 1)->sole()->id);
        $this->assertSame(7, $othersItem->fresh()?->quantity);
        $this->assertSame(4, CartItem::count());
        $this->assertSame([2, 3], [$report->moved(), $report->merged()]);
    }

    public function test_merged_records_are_deleted_for_good_so_a_rerun_merges_nothing(): void
    {
        config(['morpheus.models' => [DraftWithTrashed::class]]);
        $user = $this->user();
        $this->rules(DraftWithTrashed::class, fn (TransferRules $rules) => $rules->uniqueBy('title'));
        DraftWithTrashed::create(['user_id' => $user->id, 'title' => 'a']);
        DraftWithTrashed::create(['guest_id' => self::GUEST, 'title' => 'a']);

        $this->assertSame(1, $this->transfer($user)->merged());
        $this->assertSame(0, $this->transfer($user)->merged());
        $this->assertSame(1, DraftWithTrashed::withTrashed()->count());
    }

    public function test_unique_by_never_merges_into_a_trashed_user_record(): void
    {
        config(['morpheus.models' => [DraftWithTrashed::class]]);
        $user = $this->user();
        $this->rules(DraftWithTrashed::class, fn (TransferRules $rules) => $rules->uniqueBy('title'));
        $trashed = DraftWithTrashed::create(['user_id' => $user->id, 'title' => 'a']);
        $trashed->delete();
        $guests = DraftWithTrashed::create(['guest_id' => self::GUEST, 'title' => 'a']);

        $this->transfer($user);

        $this->assertSame($user->id, DraftWithTrashed::findOrFail($guests->id)->user_id);
        $this->assertNotNull($trashed->fresh()?->deleted_at);
    }

    public function test_a_trashed_guest_record_is_moved_without_merging(): void
    {
        config(['morpheus.models' => [DraftWithTrashed::class]]);
        $user = $this->user();
        $this->rules(DraftWithTrashed::class, fn (TransferRules $rules) => $rules->uniqueBy('title'));
        DraftWithTrashed::create(['user_id' => $user->id, 'title' => 'a']);
        $trashed = DraftWithTrashed::create(['guest_id' => self::GUEST, 'title' => 'a']);
        $trashed->delete();

        $report = $this->transfer($user);

        $this->assertSame([1, 0], [$report->moved(), $report->merged()]);
        $this->assertSame($user->id, DraftWithTrashed::withTrashed()->findOrFail($trashed->id)->user_id);
    }

    public function test_unique_by_ignores_the_user_id_column(): void
    {
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy(['user_id', 'product_id']));

        CartItem::create(['user_id' => $user->id, 'product_id' => 1]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 1]);

        $this->assertSame(1, $this->transfer($user)->merged());
    }

    public function test_unique_by_needs_a_column_besides_the_user_id_column(): void
    {
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('user_id'));

        $this->expectException(InvalidArgumentException::class);

        $this->transfer($this->user());
    }

    public function test_unique_by_matches_stored_values_not_accessors(): void
    {
        $user = $this->user();
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->uniqueBy('locale'));

        Profile::create(['user_id' => $user->id, 'locale' => 'en']);
        Profile::create(['guest_id' => self::GUEST, 'locale' => 'en']);

        $this->assertSame(1, $this->transfer($user)->merged());
    }

    public function test_unique_by_lets_the_database_collation_decide_equality(): void
    {
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('sku'));

        CartItem::create(['user_id' => $user->id, 'sku' => 'ABC']);
        CartItem::create(['guest_id' => self::GUEST, 'sku' => 'abc']);

        $this->assertSame(1, $this->transfer($user)->merged());
    }

    public function test_one_per_user_keeps_the_least_recently_updated_guest_record_when_the_user_has_none(): void
    {
        $user = $this->user();
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->onePerUser()->merge(['phone' => Merge::User, 'points' => Merge::Sum]));

        Carbon::setTestNow('2026-02-01');
        Profile::create(['guest_id' => self::GUEST, 'phone' => '555', 'points' => 5]);
        Carbon::setTestNow('2026-01-01');
        $older = Profile::create(['guest_id' => self::GUEST, 'points' => 10]);

        $report = $this->transfer($user);

        $profile = Profile::sole();
        $this->assertSame([$older->id, $user->id, '555', 15], [$profile->id, $profile->user_id, $profile->phone, $profile->points]);
        $this->assertSame([1, 1], [$report->moved(), $report->merged()]);
    }

    public function test_one_per_user_merges_into_the_users_record(): void
    {
        $user = $this->user();
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->onePerUser()->merge([
            'phone' => Merge::User,
            'timezone' => Merge::Guest,
            'locale' => fn ($guest, $user) => "{$user}+{$guest}",
            'points' => Merge::Max,
        ]));

        $profile = Profile::create(['user_id' => $user->id, 'phone' => '111', 'timezone' => 'UTC', 'locale' => 'en', 'points' => 7]);
        Profile::create(['guest_id' => self::GUEST, 'phone' => '222', 'timezone' => 'Asia/Tehran', 'locale' => 'fa', 'points' => 3]);

        $this->transfer($user);

        $profile->refresh();
        $this->assertSame(['111', 'Asia/Tehran', 'EN+FA', 7], [$profile->phone, $profile->timezone, $profile->locale, $profile->points]);
        $this->assertSame(1, Profile::count());
    }

    /**
     * @return iterable<string, array{Merge, string}>
     */
    public static function storedValues(): iterable
    {
        yield 'the kept user value' => [Merge::User, 'en'];
        yield 'the copied guest value' => [Merge::Guest, 'fa'];
    }

    #[DataProvider('storedValues')]
    public function test_a_value_taken_from_either_side_is_stored_as_it_was_not_through_its_accessor(Merge $strategy, string $stored): void
    {
        $user = $this->user();
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->onePerUser()->merge(['locale' => $strategy]));

        $profile = Profile::create(['user_id' => $user->id, 'locale' => 'en']);
        Profile::create(['guest_id' => self::GUEST, 'locale' => 'fa']);

        $this->transfer($user);

        $this->assertSame($stored, $profile->refresh()->getRawOriginal('locale'));
    }

    public function test_latest_applies_guest_records_oldest_first(): void
    {
        $user = $this->user();
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->onePerUser()->merge(['timezone' => Merge::Latest]));

        Profile::create(['user_id' => $user->id, 'timezone' => 'UTC', 'updated_at' => '2026-01-01']);
        Profile::create(['guest_id' => self::GUEST, 'timezone' => 'Asia/Tehran', 'updated_at' => '2026-03-01']);
        Profile::create(['guest_id' => self::GUEST, 'timezone' => 'Europe/Paris', 'updated_at' => '2026-02-01']);

        $this->transfer($user);

        $this->assertSame('Asia/Tehran', Profile::sole()->timezone);
    }

    public function test_an_invokable_class_from_the_container_can_resolve_a_field(): void
    {
        $user = $this->user();
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->onePerUser()->merge(['timezone' => ValidGuestTimezone::class]));

        Profile::create(['user_id' => $user->id, 'timezone' => 'UTC']);
        Profile::create(['guest_id' => self::GUEST, 'timezone' => 'Asia/Tehran']);

        $this->transfer($user);

        $this->assertSame('Asia/Tehran', Profile::sole()->timezone);
    }

    public function test_merged_records_are_deleted_before_the_kept_record_is_saved_so_unique_values_move_over(): void
    {
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->onePerUser()->merge(['phone' => Merge::Guest]));
        $user = $this->user();
        Profile::create(['user_id' => $user->id, 'phone' => '111']);
        Profile::create(['guest_id' => self::GUEST, 'phone' => '222']);

        $this->transfer($user);

        $this->assertSame('222', Profile::sole()->phone);
    }

    public function test_fields_left_out_of_merge_keep_the_kept_records_value_even_when_null(): void
    {
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->onePerUser()->merge(['phone' => Merge::User]));
        $user = $this->user();
        Profile::create(['user_id' => $user->id]);
        Profile::create(['guest_id' => self::GUEST, 'timezone' => 'UTC']);

        $this->transfer($user);

        $this->assertNull(Profile::sole()->timezone);
    }

    public function test_merging_fires_model_events_for_moved_and_merged_records(): void
    {
        $this->rules(Draft::class, fn (TransferRules $rules) => $rules->uniqueBy('title'));
        $user = $this->user();
        Draft::create(['user_id' => $user->id, 'title' => 'a']);
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        Draft::create(['guest_id' => self::GUEST, 'title' => 'b']);
        $events = [];
        Draft::updated(function () use (&$events) {
            $events[] = 'updated';
        });
        Draft::forceDeleted(function () use (&$events) {
            $events[] = 'forceDeleted';
        });

        $this->transfer($user);

        $this->assertSame(['forceDeleted', 'updated'], $events);
    }

    public function test_guest_records_never_updated_are_merged_first_on_every_database(): void
    {
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('product_id'));
        $neverUpdated = CartItem::create(['guest_id' => self::GUEST, 'product_id' => 1, 'sku' => 'never updated']);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 1, 'sku' => 'updated']);
        DB::table('cart_items')->where('id', $neverUpdated->id)->update(['updated_at' => null]);

        $this->transfer($this->user());

        $this->assertSame('never updated', CartItem::sole()->sku);
    }

    public function test_without_timestamps_the_guest_record_with_the_lowest_key_is_kept(): void
    {
        $this->rules(Draft::class, fn (TransferRules $rules) => $rules->uniqueBy('title'));
        $first = Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        // Rewriting a row moves it to the end of an unordered scan on PostgreSQL.
        Draft::whereKey($first->id)->update(['title' => 'a']);

        $user = $this->user();
        $this->transfer($user);

        $this->assertSame($first->id, Draft::ownedByUser($user)->sole()->id);
    }

    public function test_a_guest_record_merges_into_the_users_matching_record_with_the_lowest_key(): void
    {
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('sku')->merge(['quantity' => Merge::Sum]));
        $user = $this->user();
        $first = CartItem::create(['user_id' => $user->id, 'product_id' => 1, 'sku' => 'x', 'quantity' => 1]);
        CartItem::create(['user_id' => $user->id, 'product_id' => 2, 'sku' => 'x', 'quantity' => 1]);
        // Rewriting a row moves it to the end of an unordered scan on PostgreSQL.
        CartItem::whereKey($first->id)->update(['quantity' => 1]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 3, 'sku' => 'x', 'quantity' => 5]);

        $this->transfer($user);

        $this->assertSame([6, 1], CartItem::ownedByUser($user)->orderBy('id')->pluck('quantity')->all());
    }

    public function test_merging_runs_for_each_duplicate_before_it_is_deleted(): void
    {
        config(['morpheus.models' => [Cart::class]]);
        $this->rules(Cart::class, fn (TransferRules $rules) => $rules->onePerUser()->merging(
            fn (Cart $guests, Cart $users) => $guests->lines()->update(['cart_id' => $users->id]),
        ));
        $user = $this->user();
        Cart::create(['user_id' => $user->id])->lines()->create(['product_id' => 1]);
        Cart::create(['guest_id' => self::GUEST])->lines()->create(['product_id' => 2]);

        $this->transfer($user);

        $this->assertSame([1, 2], Cart::sole()->lines()->orderBy('product_id')->pluck('product_id')->all());
    }

    public function test_merging_never_runs_in_a_preview(): void
    {
        config(['morpheus.models' => [Cart::class]]);
        $this->rules(Cart::class, fn (TransferRules $rules) => $rules->onePerUser()->merging(fn () => throw new RuntimeException('Should not run.')));
        $user = $this->user();
        Cart::create(['user_id' => $user->id]);
        Cart::create(['guest_id' => self::GUEST]);

        $this->assertSame(1, Guest::from(self::GUEST)->previewTransferTo($user)->merged());
    }

    public static function rejectedWrites(): iterable
    {
        yield ['saving'];
        yield ['deleting'];
    }

    #[DataProvider('rejectedWrites')]
    public function test_a_cancelled_write_rolls_back_the_merge_and_allows_retry(string $event): void
    {
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('product_id')->merge(['quantity' => Merge::Sum]));
        $item = CartItem::create(['user_id' => $user->id, 'product_id' => 1, 'quantity' => 2]);
        $duplicate = CartItem::create(['guest_id' => self::GUEST, 'product_id' => 1, 'quantity' => 3]);
        $allow = false;
        CartItem::$event(function () use (&$allow) {
            return $allow;
        });

        $this->transferFailure($user);
        $this->assertSame(2, $item->fresh()->quantity);
        $this->assertNull($duplicate->fresh()->user_id);

        $allow = true;
        $this->assertSame(1, $this->transfer($user)->merged());
        $this->assertSame(5, $item->fresh()->quantity);
        $this->assertNull($duplicate->fresh());
    }

    public function test_scoped_custom_projection_matches_only_visible_records(): void
    {
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('sku')->merge(['quantity' => Merge::Sum]));
        $hidden = CartItem::create(['user_id' => $user->id, 'product_id' => 1, 'sku' => 'ABC', 'quantity' => 7]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 2, 'sku' => 'abc', 'quantity' => 2]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 3, 'sku' => 'ABC', 'quantity' => 3]);
        CartItem::addGlobalScope('visible', fn (Builder $query) => $query->select('cart_items.*')->where('product_id', '>', 1));

        $this->transfer($user);

        $this->assertSame(5, CartItem::ownedByUser($user)->sole()->quantity);
        $this->assertSame(7, $hidden->fresh()->quantity);
    }

    public function test_sum_preserves_each_products_total_across_shuffled_carts(): void
    {
        $random = new Randomizer(new Mt19937(42));
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('product_id')->merge(['quantity' => Merge::Sum]));

        foreach ([1, 5, 25, 100] as $products) {
            $user = $this->user();
            $totals = $rows = [];
            foreach (range(1, $products) as $product) {
                $owned = $random->getInt(0, 10);
                if ($owned > 0) {
                    CartItem::create(['product_id' => $product, 'user_id' => $user->id, 'quantity' => $owned]);
                }

                $totals[$product] = $owned;
                $copies = $random->getInt(1, 6);
                for ($i = 0; $i < $copies; $i++) {
                    $quantity = $random->getInt(1, 99);
                    $totals[$product] += $quantity;
                    $rows[] = ['product_id' => $product, 'guest_id' => self::GUEST, 'quantity' => $quantity];
                }
            }

            foreach (array_chunk($random->shuffleArray($rows), 200) as $batch) {
                CartItem::insert($batch);
            }

            $this->transfer($user);
            $this->assertSame($totals, CartItem::ownedByUser($user)->orderBy('product_id')->pluck('quantity', 'product_id')->all());
        }
    }

    public static function matchingRules(): iterable
    {
        yield 'single destination' => [true];
        yield 'by sku and product' => [false];
    }

    #[DataProvider('matchingRules')]
    public function test_batched_matches_preserve_quantities_and_preview_counts(bool $single): void
    {
        config(['morpheus.models' => [CartItem::class]]);
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => ($single ? $rules->onePerUser() : $rules->uniqueBy(['sku', 'product_id']))->merge(['quantity' => Merge::Sum]));
        $items = [];
        for ($i = 1; $i <= 120; $i++) {
            $items[] = ['user_id' => $i % 2 ? $user->id : null, 'guest_id' => $i % 2 ? null : self::GUEST, 'product_id' => $i, 'sku' => 'ABC', 'quantity' => 1];
            $items[] = ['user_id' => null, 'guest_id' => self::GUEST, 'product_id' => $i, 'sku' => 'abc', 'quantity' => $i];
        }
        foreach (array_chunk($items, 100) as $batch) {
            CartItem::insert($batch);
        }

        DB::enableQueryLog();
        $preview = Guest::from(self::GUEST)->previewTransferTo($user);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThanOrEqual($single ? 2 : 8, count($queries));

        $report = $this->transfer($user);
        $this->assertSame([$preview->moved(), $preview->merged()], [$report->moved(), $report->merged()]);
        $this->assertSame($single ? 180 : 120, $report->merged());
        $this->assertEquals(7380, CartItem::ownedByUser($user)->sum('quantity'));
        $this->assertTrue($this->transfer($user)->isEmpty());
    }
}
