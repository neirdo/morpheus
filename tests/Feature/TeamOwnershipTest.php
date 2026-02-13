<?php

namespace Morpheus\Tests\Feature;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Morpheus\Events\GuestTransferred;
use Morpheus\Guest;
use Morpheus\Tests\Fixtures\TeamProject;
use Morpheus\Tests\Fixtures\User;
use Morpheus\Tests\TestCase;

/**
 * TeamProject overrides userIdFor() to store the user's team.
 */
class TeamOwnershipTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('morpheus.models', [TeamProject::class]);
    }

    public function test_records_a_logged_in_user_creates_get_their_teams_id(): void
    {
        $this->visitAsGuest(Guest::from(self::GUEST));
        $this->actingAs($this->member(team: 7));

        $this->assertSame(7, TeamProject::create(['name' => 'a'])->team_id);
    }

    public function test_the_ownership_scopes_and_check_use_the_teams_id(): void
    {
        $member = $this->member(team: 7);
        $teams = TeamProject::create(['team_id' => 7, 'name' => 'a']);
        TeamProject::create(['team_id' => $member->id, 'name' => 'b']);
        $this->visitAsGuest(Guest::from(self::GUEST));
        $this->actingAs($member);

        $this->assertSame([$teams->id], TeamProject::ownedByUser($member)->pluck('id')->all());
        $this->assertSame([$teams->id], TeamProject::ownedByCurrentOwner()->pluck('id')->all());
        $this->assertTrue($teams->isOwnedByCurrentOwner());
    }

    public function test_a_transfer_and_its_preview_give_records_to_the_team_and_report_the_user(): void
    {
        Event::fake([GuestTransferred::class]);
        $member = $this->member(team: 7);
        TeamProject::create(['guest_id' => self::GUEST, 'name' => 'a']);

        $preview = Guest::from(self::GUEST)->previewTransferTo($member);
        $report = $this->transfer($member);

        $this->assertSame([1, 1], [$preview->moved(), $report->moved()]);
        $this->assertSame([$member->id, $member->id], [$preview->userId, $report->userId]);
        $this->assertSame(7, TeamProject::sole()->team_id);
        Event::assertDispatched(GuestTransferred::class, fn (GuestTransferred $event) => $event->user->is($member));
    }

    public function test_two_members_of_a_team_cant_transfer_at_once(): void
    {
        Sleep::fake(syncWithCarbon: true);
        Cache::lock('morpheus:user:7', 60)->get();

        $this->assertInstanceOf(LockTimeoutException::class, $this->transferFailure($this->member(team: 7))->getPrevious());
    }

    public function test_the_command_gives_the_records_to_the_team_of_the_user_it_finds(): void
    {
        $member = $this->member(team: 7);
        TeamProject::create(['guest_id' => self::GUEST, 'name' => 'a']);

        $this->artisan('morpheus:transfer', ['guest' => self::GUEST, 'user' => $member->id])->assertSuccessful();

        $this->assertSame(7, TeamProject::sole()->team_id);
    }

    private function member(int $team): User
    {
        return User::create(['team_id' => $team]);
    }
}
