<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class Note extends Model
{
    use HasTransferRules;

    public const string GUEST_ID = 'visitor_id';

    public const string USER_ID = 'account_id';

    public $timestamps = false;

    protected $connection = 'second';

    protected $guarded = [];
}
