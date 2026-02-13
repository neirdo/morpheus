<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class CartItem extends Model
{
    use HasTransferRules;

    protected $guarded = [];
}
