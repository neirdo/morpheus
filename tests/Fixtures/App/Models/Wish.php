<?php

namespace Morpheus\Tests\Fixtures\App\Models;

use Illuminate\Database\Eloquent\Model;
use Morpheus\HasGuestOwnership;

class Wish extends Model
{
    use HasGuestOwnership;

    public $timestamps = false;

    protected $table = 'drafts';

    protected $guarded = [];
}
