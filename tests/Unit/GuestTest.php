<?php

namespace Morpheus\Tests\Unit;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Morpheus\Guest;
use PHPUnit\Framework\TestCase;

class GuestTest extends TestCase
{
    public function test_a_guest_id_cannot_be_empty(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Guest::from('');
    }

    public function test_new_guests_get_random_version_4_uuids(): void
    {
        $this->assertTrue(Str::isUuid(Guest::random()->id, 4));
        $this->assertNotSame(Guest::random()->id, Guest::random()->id);
    }

    public function test_a_guest_is_a_value_that_casts_to_its_id_and_compares_by_id(): void
    {
        $guest = Guest::random();

        $this->assertSame($guest->id, (string) $guest);
        $this->assertTrue($guest->is(Guest::from($guest->id)));
        $this->assertFalse($guest->is(Guest::random()));
        $this->assertFalse($guest->is(null));
    }
}
