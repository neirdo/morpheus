<?php

namespace Morpheus\Contracts;

use Illuminate\Http\Request;
use Morpheus\Guest;
use Symfony\Component\HttpFoundation\Response;

interface GuestIdentifier
{
    /**
     * The guest the client sent, or null when its credential is missing or invalid.
     */
    public function read(Request $request): ?Guest;

    /**
     * Send the guest credential to the client. Runs on every response of a request
     * that has a guest, so the client can renew its credential.
     */
    public function attach(Request $request, Response $response, Guest $guest): void;

    /**
     * Tell the client to drop the guest credential.
     */
    public function forget(Request $request, Response $response, Guest $guest): void;
}
