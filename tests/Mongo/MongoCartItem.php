<?php

namespace Morpheus\Tests\Mongo;

use MongoDB\Laravel\Eloquent\Model;
use Morpheus\Tests\Fixtures\HasTransferRules;

class MongoCartItem extends Model
{
    use HasTransferRules;

    protected $connection = 'mongodb';

    protected $table = 'cart_items';

    protected $guarded = [];
}
