<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class Profile extends Model
{
    use HasTransferRules;

    protected $guarded = [];

    /**
     * @return Attribute<uppercase-string|null, never>
     */
    protected function locale(): Attribute
    {
        return Attribute::get(fn (mixed $value) => is_string($value) ? strtoupper($value) : null);
    }
}
