<?php

namespace Morpheus\Tests\Fixtures\Discovery;

use Illuminate\Database\Eloquent\Model;
use Morpheus\HasGuestOwnership;

abstract class OwnedModel extends Model
{
    use HasGuestOwnership;
}
