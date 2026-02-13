<?php

namespace Morpheus\Tests\Fixtures;

use Illuminate\Contracts\Validation\Factory as Validator;

class ValidGuestTimezone
{
    public function __construct(
        private Validator $validator,
    ) {}

    public function __invoke(?string $guest, ?string $user): ?string
    {
        return $this->validator->make(['timezone' => $guest], ['timezone' => 'required|timezone'])->fails() ? $user : $guest;
    }
}
