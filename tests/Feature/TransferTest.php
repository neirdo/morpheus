<?php

namespace Morpheus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Morpheus\CurrentVisitor;
use Morpheus\Events\GuestTransferred;
use Morpheus\Facades\Morpheus;
use Morpheus\Guest;
use Morpheus\Merge;
use Morpheus\Tests\Fixtures\App\Models\Wish;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\Fixtures\Draft;
use Morpheus\Tests\Fixtures\Note;
use Morpheus\Tests\Fixtures\Profile;
use Morpheus\Tests\Fixtures\RecordingHandler;
use Morpheus\Tests\Fixtures\User;
use Morpheus\Tests\Fixtures\UserScopedDraft;
use Morpheus\Tests\TestCase;
use Morpheus\TransferCount;
use Morpheus\TransferRules;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class TransferTest extends TestCase
{
    public function test_it_moves_the_guests_records_without_a_user(): void
    {
        $user = $this->user();
        $other = $this->user();

        $mine = Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        $othersRecord = Draft::create(['guest_id' => self::GUEST, 'user_id' => $other->id, 'title' => 'b']);
        $otherGuests = Draft::create(['guest_id' => self::OTHER_GUEST, 'title' => 'c']);

        $report = $this->transfer($user);

        $this->assertSame($user->id, $mine->fresh()?->user_id);
        $this->assertSame($other->id, $othersRecord->fresh()?->user_id);
        $this->assertNull($otherGuests->fresh()?->user_id);
        $this->assertSame([1, 0], [$report->forModel(Draft::class)->moved, $report->merged()]);
    }

    public function test_soft_deleted_records_stay_with_the_guest(): void
    {
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a'])->delete();

        $this->transfer($this->user());

        $this->assertNull(Draft::withTrashed()->sole()->user_id);
    }

    public function test_the_transfer_query_can_be_overridden_to_see_records_a_global_scope_hides(): void
    {
        config(['morpheus.models' => [UserScopedDraft::class]]);
        $user = $this->user();
        $this->rules(UserScopedDraft::class, fn (TransferRules $rules) => $rules->uniqueBy('title'));

        Draft::create(['user_id' => $user->id, 'title' => 'a']);
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        Draft::create(['guest_id' => self::GUEST, 'title' => 'b']);

        $report = $this->transfer($user);

        $this->assertSame([1, 1], [$report->moved(), $report->merged()]);
        $this->assertSame(['a', 'b'], Draft::ownedByUser($user)->orderBy('title')->pluck('title')->all());
    }

    public function test_a_handler_closure_takes_over(): void
    {
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->using(function (Builder $records, Guest $guest, Authenticatable $owner) {
            $records->update(['user_id' => $owner->getAuthIdentifier(), 'quantity' => 9]);
        }));

        CartItem::create(['guest_id' => self::GUEST]);
        CartItem::create(['guest_id' => self::OTHER_GUEST]);

        $report = $this->transfer($user);

        $this->assertSame([9], CartItem::ownedByUser($user)->pluck('quantity')->all());
        $this->assertSame([1, 0], [$report->forModel(CartItem::class)->handled, $report->merged()]);
    }

    public function test_a_handler_class_comes_from_the_container_and_receives_the_guest_and_the_user(): void
    {
        $this->app->instance(RecordingHandler::class, $handler = new RecordingHandler);
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->using(RecordingHandler::class));
        $user = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->transfer($user);

        [$guest, $receivedUser, $userId] = $handler->received ?? $this->fail('The handler was not called.');
        $this->assertSame([self::GUEST, $user->id], [$guest->id, $userId]);
        $this->assertTrue($receivedUser->is($user));
    }

    public function test_a_handler_is_not_called_without_records(): void
    {
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->using(fn () => throw new RuntimeException('Should not run.')));

        $this->assertTrue($this->transfer($this->user())->isEmpty());
    }

    public function test_a_preview_counts_without_writing_dispatching_or_forgetting(): void
    {
        Event::fake([GuestTransferred::class]);
        $this->visitAsGuest(Guest::from(self::GUEST));
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('product_id')->merge(['quantity' => Merge::Sum]));
        $this->rules(Profile::class, fn (TransferRules $rules) => $rules->using(fn () => throw new RuntimeException('Should not run.')));

        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        CartItem::create(['user_id' => $user->id, 'product_id' => 1, 'quantity' => 1]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 1, 'quantity' => 1]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 2]);
        Profile::create(['guest_id' => self::GUEST]);

        $report = Morpheus::guest()?->previewTransferTo($user);

        $this->assertTrue($report?->isPreview());
        $this->assertEquals([
            CartItem::class => new TransferCount(moved: 1, merged: 1),
            Draft::class => new TransferCount(moved: 1),
            Profile::class => new TransferCount(handled: 1),
        ], $report->countsByModel());
        $this->assertNull(Draft::sole()->user_id);
        $this->assertSame(2, CartItem::ownedByAnyGuest()->count());
        $this->assertSame(1, CartItem::ownedByUser($user)->sole()->quantity);
        $this->assertSame(1, Profile::count());
        $this->assertSame(self::GUEST, Morpheus::guest()?->id);
        Event::assertNotDispatched(GuestTransferred::class);
    }

    public function test_a_transfer_dispatches_guest_transferred_with_the_guest_the_user_and_the_report(): void
    {
        Event::fake([GuestTransferred::class]);
        $user = $this->user();
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        $report = $this->transfer($user);

        Event::assertDispatched(GuestTransferred::class, fn (GuestTransferred $event) => $event->report === $report
            && $event->guest->id === self::GUEST
            && $event->user->is($user));
    }

    public function test_an_empty_transfer_still_dispatches_guest_transferred(): void
    {
        Event::fake([GuestTransferred::class]);

        $this->transfer($this->user());

        Event::assertDispatched(GuestTransferred::class, fn (GuestTransferred $event) => $event->report->isEmpty());
    }

    public function test_guest_transferred_serializes_the_user_as_an_id_for_queued_listeners(): void
    {
        Event::fake([GuestTransferred::class]);
        $user = $this->user();
        $this->transfer($user);
        $event = Event::dispatched(GuestTransferred::class)->sole()[0];

        User::whereKey($user->id)->update(['password' => 'changed']);

        $this->assertSame('changed', unserialize(serialize($event))->user->password);
    }

    public function test_guest_transferred_reaches_an_event_fake_set_up_after_an_earlier_transfer(): void
    {
        $user = $this->user();
        $this->transfer($user, guest: self::OTHER_GUEST);
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        Event::fake([GuestTransferred::class]);

        $this->transfer($user);

        Event::assertDispatched(GuestTransferred::class);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function transferredGuests(): iterable
    {
        yield 'the current guest' => [self::GUEST, null];
        yield 'another guest' => [self::OTHER_GUEST, self::GUEST];
    }

    #[DataProvider('transferredGuests')]
    public function test_only_transferring_the_current_guest_forgets_it(string $transferred, ?string $current): void
    {
        $this->visitAsGuest(Guest::from(self::GUEST));

        $this->transfer($this->user(), guest: $transferred);

        $this->assertSame($current, Morpheus::guest()?->id);
    }

    public function test_misconfigured_rules_throw_without_forgetting_the_current_guest(): void
    {
        $this->visitAsGuest(Guest::from(self::GUEST));
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('user_id'));

        try {
            Morpheus::guest()?->transferTo($this->user());
            $this->fail('The rules should have been refused.');
        } catch (InvalidArgumentException) {
            $this->assertSame(self::GUEST, Morpheus::guest()?->id);
        }
    }

    public function test_an_unsaved_user_cannot_receive_a_transfer(): void
    {
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);

        try {
            $this->transfer(new User);
            $this->fail('The transfer should have been refused.');
        } catch (InvalidArgumentException) {
            $this->assertNull(Draft::sole()->user_id);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function unsearchableModelsDirectories(): iterable
    {
        yield 'missing' => [false];
        yield 'outside the autoloader' => [true];
    }

    #[DataProvider('unsearchableModelsDirectories')]
    public function test_by_default_an_app_models_directory_that_cant_be_searched_is_skipped(bool $exists): void
    {
        config(['morpheus.models' => null]);
        $appPath = sys_get_temp_dir().'/morpheus-'.bin2hex(random_bytes(4));
        $this->app->useAppPath($appPath);

        if ($exists) {
            mkdir("{$appPath}/Models", recursive: true);
        }

        try {
            $this->assertTrue($this->transfer($this->user())->isEmpty());
        } finally {
            if ($exists) {
                rmdir("{$appPath}/Models");
                rmdir($appPath);
            }
        }
    }

    public function test_by_default_the_models_in_app_models_take_part(): void
    {
        config(['morpheus.models' => null]);
        $this->app->useAppPath(__DIR__.'/../Fixtures/App');
        Wish::create(['guest_id' => self::GUEST, 'title' => 'a']);

        $this->assertSame(1, $this->transfer($this->user())->forModel(Wish::class)->moved);
    }

    public function test_options_are_read_afresh_in_each_request_or_job(): void
    {
        $user = $this->user();
        Draft::create(['guest_id' => self::GUEST, 'title' => 'a']);
        $this->actingAs($user, 'web');

        config(['morpheus.header' => 'X-Tenant-Guest', 'morpheus.guards' => ['sanctum'], 'morpheus.models' => [Note::class]]);
        $this->app->forgetScopedInstances();

        $this->assertNull(app(CurrentVisitor::class)->user());
        $this->assertTrue($this->transfer($user)->isEmpty());
        $this->postJson('api/cart', headers: ['X-Tenant-Guest' => ''])->assertHeader('X-Tenant-Guest');
    }
}
