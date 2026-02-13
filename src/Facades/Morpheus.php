<?php

namespace Morpheus\Facades;

use Illuminate\Support\Facades\Facade;
use Morpheus\CurrentVisitor;

/**
 * @method static \Morpheus\Guest|null guest()
 * @method static \Morpheus\Guest|null ensureGuest()
 * @method static void forgetGuest()
 * @method static \Illuminate\Contracts\Auth\Authenticatable|null user()
 * @method static \Illuminate\Contracts\Auth\Authenticatable|\Morpheus\Guest|null owner()
 *
 * @see CurrentVisitor
 */
final class Morpheus extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return CurrentVisitor::class;
    }
}
