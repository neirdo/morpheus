<?php

namespace Morpheus\Tests\Fixtures\Inheritance;

/**
 * Single-table inheritance: stored in its parent's table.
 */
class GiftCard extends Product
{
    protected $table = 'products';
}
