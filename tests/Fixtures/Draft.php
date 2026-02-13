<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Draft extends Model
{
    use HasTransferRules, SoftDeletes;

    public $timestamps = false;

    protected $guarded = [];
}
