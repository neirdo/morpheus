<?php

namespace Morpheus\Exceptions;

use RuntimeException;

final class LockExpired extends RuntimeException
{
    public function __construct(int $lockSeconds)
    {
        parent::__construct("A transfer lock expired before the transfer committed; raise morpheus.lock_seconds, now {$lockSeconds}.");
    }
}
