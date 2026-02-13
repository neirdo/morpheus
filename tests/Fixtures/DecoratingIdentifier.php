<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Http\Request;
use Morpheus\Contracts\GuestIdentifier;
use Morpheus\Guest;
use Morpheus\Http\HeaderCookieIdentifier;
use Symfony\Component\HttpFoundation\Response;

class DecoratingIdentifier implements GuestIdentifier
{
    public function __construct(
        private HeaderCookieIdentifier $identifier,
    ) {}

    public function read(Request $request): ?Guest
    {
        return $this->identifier->read($request);
    }

    public function attach(Request $request, Response $response, Guest $guest): void
    {
        $this->identifier->attach($request, $response, $guest);
        $response->headers->set('X-Decorated', $guest->id);
    }

    public function forget(Request $request, Response $response, Guest $guest): void
    {
        $this->identifier->forget($request, $response, $guest);
    }
}
