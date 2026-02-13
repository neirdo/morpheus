<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class DraftWithTrashed extends Model
{
    use HasTransferRules, SoftDeletes;

    public $timestamps = false;

    protected $table = 'drafts';

    protected $guarded = [];

    /**
     * @return Builder<static>
     */
    public function newGuestTransferQuery(): Builder
    {
        return static::query()->withTrashed();
    }
}
