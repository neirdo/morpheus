<?php

namespace Morpheus\Testing;

use Illuminate\Support\Facades\Config;
use Morpheus\Guest;
use Morpheus\Http\GuestTokens;
use Morpheus\Http\GuestTransport;
use Morpheus\Identity\VisitorState;

/**
 * For Laravel test cases: act as a guest in HTTP requests and in code that runs outside them.
 */
trait InteractsWithGuests
{
    /**
     * Send guest tokens with the following requests, through the configured
     * header and cookie, and make it the current request's guest.
     */
    public function visitAsGuest(?Guest $guest = null): Guest
    {
        $guest ??= Guest::random();
        $tokens = app(GuestTokens::class);
        $header = Config::get('morpheus.header');
        $cookie = Config::get('morpheus.cookie');

        if (is_string($header)) {
            $this->withHeader($header, $tokens->issue($guest, GuestTransport::Header));
        }

        if (is_string($cookie)) {
            $this->withUnencryptedCookie($cookie, $tokens->issue($guest, GuestTransport::Cookie));
        }

        app(VisitorState::class)->setGuest($guest);

        return $guest;
    }
}
