<?php

namespace Morpheus\Tests\Benchmarks;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Morpheus\Guest;
use Morpheus\Merge;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\TestCase;
use Morpheus\TransferRules;
use PHPUnit\Framework\Attributes\DataProvider;

class TransferBenchmark extends TestCase
{
    public static function workloads(): iterable
    {
        foreach ([100, 1000] as $size) {
            foreach (['move', 'onePerUser', 'distinct', 'existing'] as $scenario) {
                yield "$scenario-$size" => [$scenario, $size];
            }
        }
    }

    #[DataProvider('workloads')]
    public function test_transfer(string $scenario, int $size): void
    {
        config(['morpheus.models' => [CartItem::class]]);
        $user = $this->user();
        $guest = Guest::from(self::GUEST);
        if ($scenario !== 'move') {
            $this->rules(CartItem::class, function (TransferRules $rules) use ($scenario) {
                $duplicates = $scenario === 'onePerUser' ? $rules->onePerUser() : $rules->uniqueBy('product_id');
                $duplicates->merge(['quantity' => Merge::Sum]);
            });
        }

        foreach (array_chunk(range(1, $size), 200) as $products) {
            CartItem::insert(array_map(fn ($id) => ['guest_id' => self::GUEST, 'product_id' => $id], $products));
            if ($scenario === 'existing') {
                CartItem::insert(array_map(fn ($id) => ['user_id' => $user->id, 'product_id' => $id], $products));
            }
        }

        $queries = $bindings = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries, &$bindings) {
            $queries++;
            $bindings += count($query->bindings);
        });

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $start = hrtime(true);
        $report = $guest->transferTo($user);
        $milliseconds = (hrtime(true) - $start) / 1e6;
        $peak = (memory_get_peak_usage() - $before) / 1048576;

        fprintf(STDERR, "%s %d | %d queries | %d bindings | %.1f ms | %.2f MiB\n", $scenario, $size, $queries, $bindings, $milliseconds, $peak);

        $this->assertSame($size, $report->moved() + $report->merged());
        $this->assertSame($scenario === 'onePerUser' ? 1 : $size, CartItem::ownedByUser($user)->count());
        $this->assertSame($scenario === 'existing' ? 2 * $size : $size, (int) CartItem::ownedByUser($user)->sum('quantity'));
    }
}
