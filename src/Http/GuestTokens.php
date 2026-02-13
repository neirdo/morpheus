<?php

namespace Morpheus\Http;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use InvalidArgumentException;
use Morpheus\Guest;
use SensitiveParameter;

/** @internal */
final readonly class GuestTokens
{
    public function __construct(
        private StringEncrypter $encrypter,
        private int $minutes,
    ) {
        if ($minutes < 1) {
            throw new InvalidArgumentException('morpheus.token_lifetime must be at least one minute.');
        }
    }

    public function issue(Guest $guest, GuestTransport $transport): string
    {
        $expires = now()->addMinutes($this->minutes)->getTimestamp();

        return $this->encrypter->encryptString("morpheus:{$transport->name}:{$expires}:{$guest->id}");
    }

    public function read(#[SensitiveParameter] mixed $token, GuestTransport $transport): ?Guest
    {
        if (! is_string($token) || $token === '') {
            return null;
        }

        try {
            $payload = $this->encrypter->decryptString($token);
        } catch (DecryptException) {
            return null;
        }

        $parts = explode(':', $payload, 4);
        if (count($parts) !== 4 || $parts[0] !== 'morpheus' || $parts[1] !== $transport->name) {
            return null;
        }

        [, , $expires, $id] = $parts;

        return ctype_digit($expires) && (int) $expires > now()->getTimestamp() && $id !== ''
            ? Guest::from($id)
            : null;
    }
}
