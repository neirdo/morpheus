<?php

namespace Morpheus\Tests\Fixtures\Inheritance;

use Illuminate\Database\Eloquent\Model;
use Morpheus\HasGuestOwnership;

class Product extends Model
{
    use HasGuestOwnership;
}
