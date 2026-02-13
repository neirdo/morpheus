<?php

namespace Morpheus\Tests\Unit;

use Illuminate\Support\Carbon;
use Morpheus\Merge;
use Morpheus\Tests\Fixtures\Draft;
use Morpheus\Tests\Fixtures\Profile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MergeTest extends TestCase
{
    /**
     * @return iterable<string, array{Merge, mixed, mixed, mixed}>
     */
    public static function builtIn(): iterable
    {
        yield 'user wins' => [Merge::User, 'g', 'u', 'u'];
        yield 'user falls back to guest' => [Merge::User, 'g', null, 'g'];
        yield 'guest wins' => [Merge::Guest, 'g', 'u', 'g'];
        yield 'guest falls back to user' => [Merge::Guest, null, 'u', 'u'];
        yield 'latest without timestamps prefers guest' => [Merge::Latest, 'g', 'u', 'g'];
        yield 'sum' => [Merge::Sum, 2, 3, 5];
        yield 'sum skips null' => [Merge::Sum, null, 3, 3];
        yield 'sum of nulls' => [Merge::Sum, null, null, null];
        yield 'max' => [Merge::Max, 2, 3, 3];
        yield 'max skips null' => [Merge::Max, null, -1, -1];
        yield 'max of booleans is or' => [Merge::Max, false, true, true];
        yield 'min' => [Merge::Min, 2, 3, 2];
        yield 'min skips null' => [Merge::Min, 4, null, 4];
        yield 'min of booleans is and' => [Merge::Min, false, true, false];
    }

    #[DataProvider('builtIn')]
    public function test_each_built_in_strategy_resolves_a_field(Merge $strategy, mixed $guest, mixed $user, mixed $expected): void
    {
        $this->assertSame($expected, $strategy->resolve($guest, $user, new Draft, new Draft));
    }

    /**
     * @return iterable<string, array{string, string, ?string, ?string, ?string}>
     */
    public static function latest(): iterable
    {
        yield 'guest newer' => ['2026-01-01', '2026-02-01', 'g', 'u', 'g'];
        yield 'user newer' => ['2026-02-01', '2026-01-01', 'g', 'u', 'u'];
        yield 'tie goes to guest' => ['2026-01-01', '2026-01-01', 'g', 'u', 'g'];
        yield 'newer guest has no value' => ['2026-01-01', '2026-02-01', null, 'u', 'u'];
        yield 'newer user has no value' => ['2026-02-01', '2026-01-01', 'g', null, 'g'];
    }

    #[DataProvider('latest')]
    public function test_latest_takes_the_more_recently_updated_side(string $userUpdated, string $guestUpdated, ?string $guest, ?string $user, ?string $expected): void
    {
        $this->assertSame($expected, Merge::Latest->resolve($guest, $user, $this->profile($guestUpdated), $this->profile($userUpdated)));
    }

    private function profile(string $updatedAt): Profile
    {
        return (new Profile)->setRawAttributes(['updated_at' => Carbon::parse($updatedAt)]);
    }
}
