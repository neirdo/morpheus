<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * @property int $id
 * @property int $team_id
 */
class User extends Authenticatable
{
    protected $guarded = [];
}
