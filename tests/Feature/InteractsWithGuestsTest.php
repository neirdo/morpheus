<?php

namespace Morpheus\Tests\Feature;

use Morpheus\Facades\Morpheus;
use Morpheus\Guest;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\TestCase;

class InteractsWithGuestsTest extends TestCase
{
    public function test_visiting_as_a_guest_sends_its_id_to_web_and_api_routes(): void
    {
        $this->visitAsGuest(Guest::from(self::GUEST));

        $this->get('guest')->assertExactJson(['guest' => self::GUEST]);
        $this->getJson('api/guest')->assertExactJson(['guest' => self::GUEST]);
    }

    public function test_visiting_as_a_guest_works_with_the_header_turned_off(): void
    {
        config(['morpheus.header' => null]);

        $this->visitAsGuest(Guest::from(self::GUEST));

        $this->get('guest')->assertExactJson(['guest' => self::GUEST]);
    }

    public function test_visiting_as_a_guest_works_outside_http(): void
    {
        $guest = $this->visitAsGuest();

        $this->assertTrue(str($guest->id)->isUuid());
        $this->assertTrue($guest->is(Morpheus::guest()));
        $this->assertSame($guest->id, CartItem::create()->guest_id);
    }
}
