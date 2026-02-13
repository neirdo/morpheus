<?php

namespace ShopModule;

use Illuminate\Database\Eloquent\Model;
use Morpheus\HasGuestOwnership;

class Basket extends Model
{
    use HasGuestOwnership;
}
