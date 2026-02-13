<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class UserScopedDraft extends Model
{
    use HasTransferRules;

    public $timestamps = false;

    protected $table = 'drafts';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope('mine', fn (Builder $query) => $query->where('user_id', Auth::id()));
    }

    /**
     * @return Builder<static>
     */
    public function newGuestTransferQuery(): Builder
    {
        return static::query()->withoutGlobalScope('mine');
    }
}
