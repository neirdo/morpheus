<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Foundation\Bus\Dispatchable;

class CreateCartItem
{
    use Dispatchable;

    public function handle(): void
    {
        rescue(fn () => CartItem::create());
    }
}
