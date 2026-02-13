<?php

namespace Morpheus\Events;

use Morpheus\Guest;

final readonly class GuestCreated
{
    public function __construct(
        public Guest $guest,
    ) {}
}
