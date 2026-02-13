<?php

namespace Morpheus\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Queue\SerializesModels;
use Morpheus\Guest;
use Morpheus\TransferReport;

/**
 * Dispatched after every transfer, empty or not, once the transactions it
 * wrote in have committed.
 */
final class GuestTransferred
{
    use SerializesModels;

    public function __construct(
        public Guest $guest,
        public Authenticatable $user,
        public TransferReport $report,
    ) {}
}
