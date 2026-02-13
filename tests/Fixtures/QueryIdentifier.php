<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Http\Request;
use Morpheus\Contracts\GuestIdentifier;
use Morpheus\Guest;
use Symfony\Component\HttpFoundation\Response;

class QueryIdentifier implements GuestIdentifier
{
    public function read(Request $request): ?Guest
    {
        $id = $request->query->getString('guest');

        return $id === '' ? null : Guest::from($id);
    }

    public function attach(Request $request, Response $response, Guest $guest): void
    {
        $response->headers->set('X-Seen', $guest->id);
    }

    public function forget(Request $request, Response $response, Guest $guest): void {}
}
