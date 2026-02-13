<?php

namespace Morpheus\Tests\Unit;

use Morpheus\Guest;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\Fixtures\Draft;
use Morpheus\Tests\Fixtures\Note;
use Morpheus\Tests\Fixtures\Profile;
use Morpheus\TransferCount;
use Morpheus\TransferReport;
use PHPUnit\Framework\TestCase;

class TransferReportTest extends TestCase
{
    public function test_totals_add_up_every_model(): void
    {
        $report = TransferReport::transferred(Guest::random(), 7, [
            CartItem::class => new TransferCount(moved: 2, merged: 1),
            Profile::class => new TransferCount(moved: 1, merged: 3, handled: 4),
        ]);

        $this->assertSame([3, 4, 4], [$report->moved(), $report->merged(), $report->handled()]);
    }

    public function test_models_with_nothing_to_transfer_are_left_out(): void
    {
        $report = TransferReport::transferred(Guest::random(), 7, [
            CartItem::class => new TransferCount(moved: 2),
            Draft::class => new TransferCount,
        ]);

        $this->assertSame([CartItem::class], array_keys($report->countsByModel()));
        $this->assertFalse($report->isEmpty());
        $this->assertTrue(TransferReport::transferred(Guest::random(), 7, [Draft::class => new TransferCount])->isEmpty());
    }

    public function test_for_model_answers_an_empty_count_for_any_model(): void
    {
        $report = TransferReport::transferred(Guest::random(), 7, [
            CartItem::class => new TransferCount(moved: 2),
            Draft::class => new TransferCount,
        ]);

        $this->assertEquals(new TransferCount(moved: 2), $report->forModel(CartItem::class));
        $this->assertEquals(new TransferCount, $report->forModel(Draft::class));
        $this->assertEquals(new TransferCount, $report->forModel(Note::class));
    }

    public function test_it_serializes_to_a_stable_shape(): void
    {
        $guest = Guest::random();
        $report = TransferReport::previewed($guest, 7, [Draft::class => new TransferCount(moved: 1)]);
        $expected = [
            'guest_id' => $guest->id,
            'user_id' => 7,
            'preview' => true,
            'models' => [Draft::class => ['moved' => 1, 'merged' => 0, 'handled' => 0]],
        ];

        $this->assertSame($expected, $report->toArray());
        $this->assertSame($expected, json_decode((string) json_encode($report), true));
        $this->assertSame($expected['models'], json_decode((string) json_encode($report->countsByModel()), true));
    }
}
