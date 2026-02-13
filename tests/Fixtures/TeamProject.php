<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Morpheus\HasGuestOwnership;

/**
 * Owned by the user's team rather than the user.
 */
class TeamProject extends Model
{
    use HasGuestOwnership;

    public const string USER_ID = 'team_id';

    public $timestamps = false;

    protected $guarded = [];

    public function userIdFor(Authenticatable $user): int|string
    {
        /** @var User $user */
        return $user->team_id;
    }
}
