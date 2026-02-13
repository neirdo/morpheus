<?php

namespace Morpheus\Tests\Fixtures;

use Morpheus\HasGuestOwnership;
use Morpheus\Tests\TestCase;
use Morpheus\TransferRules;

/**
 * Takes the rules a test sets with TestCase::rules().
 */
trait HasTransferRules
{
    use HasGuestOwnership;

    public function transferRules(TransferRules $rules): void
    {
        $define = TestCase::rulesFor(static::class);

        if ($define !== null) {
            $define($rules);
        }
    }
}
