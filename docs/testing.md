# Testing your app

## Acting as a guest

Add the `Morpheus\Testing\InteractsWithGuests` trait to your test case, and call `visitAsGuest()`:

```php
use Morpheus\Testing\InteractsWithGuests;

class CartTest extends TestCase
{
    use InteractsWithGuests;

    public function test_a_guest_can_add_to_the_cart(): void
    {
        $guest = $this->visitAsGuest();

        $this->postJson('/api/cart', ['product_id' => 1])->assertCreated();

        $this->assertSame(1, CartItem::ownedByGuest($guest)->count());
    }
}
```

`visitAsGuest()` sends guest tokens with subsequent test requests through the configured header and cookie, so the default identifier replies in the header when both transports are enabled. It also sets the current guest for code run outside HTTP, such as a factory. It returns the `Guest`: pass one, or nothing for a random one.

```php
$guest = $this->visitAsGuest();

CartItem::factory()->create(); // guest_id is the guest's
```

`visitAsGuest()` only knows the header and cookie. With a custom `identifier`, supply the credential your identifier expects.

### After an HTTP call

Once a test has made an HTTP call, code outside HTTP runs as it would outside the `IdentifyGuest` middleware: there is no current guest, so a record created there gets no guest ID. Create guest records before the call, or call `visitAsGuest()` again:

```php
$guest = $this->visitAsGuest();
$this->postJson('/api/cart', ['product_id' => 1]);

$this->visitAsGuest($guest);
CartItem::factory()->create(); // guest_id is the guest's again
```

## Without `InteractsWithGuests`

Reuse the response token as a client would. A database guest ID alone cannot authenticate a request.

```php
$response = $this->postJson('/api/cart', ['product_id' => 1], ['X-Guest-Token' => '']);
$token = $response->headers->get('X-Guest-Token');
$this->getJson('/api/cart', ['X-Guest-Token' => $token]);

$response = $this->post('/cart', ['product_id' => 1]);
$cookie = $response->getCookie('morpheus_guest', decrypt: false);
$this->withUnencryptedCookie('morpheus_guest', $cookie->getValue())->get('/cart');
```

The token is already encrypted. Using `withUnencryptedCookie()` prevents Laravel from encrypting it twice. JSON requests send cookies only with `withCredentials()`.

To seed records outside HTTP, set the column to a domain ID.

```php
$guest = \Morpheus\Guest::random();
CartItem::factory()->create(['guest_id' => $guest->id]);
```

## Asserting a transfer

`actingAs()` on a session guard such as `web` doesn't log in: it sets the user without a `Login` event, so it doesn't transfer the guest. To test the automatic transfer, post to your login route:

```php
public function test_logging_in_keeps_the_cart(): void
{
    $user = User::factory()->create();
    $this->visitAsGuest();
    CartItem::factory()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertCookieExpired('morpheus_guest');

    $this->assertSame($user->id, CartItem::sole()->user_id);
}
```

Or transfer directly, which also lets you inspect the [report](transfers.md#the-report):

```php
$user = User::factory()->create();
$guest = $this->visitAsGuest();
CartItem::factory()->create();

$report = $guest->transferTo($user);

$this->assertSame(1, $report->forModel(CartItem::class)->moved);
```

`actingAs()` on a token guard, such as `Sanctum::actingAs()`, does transfer on the next request that sends a valid guest token, as a [token login](transfers.md#when-transfers-run) would.

## Events

Fake only Morpheus's events:

```php
use Morpheus\Events\GuestTransferred;

Event::fake([GuestTransferred::class]);

// ...

Event::assertDispatched(
    GuestTransferred::class,
    fn ($event) => $event->user->is($user),
);
```

`Event::fake()` without arguments fakes every event. That stops the model event that fills in `guest_id` and `user_id`, and the `Login` listener, so logging in no longer transfers the guest.

### Testing a listener

To unit-test a `GuestTransferred` listener without running a transfer, build a report with `TransferReport::transferred()`. Previews never dispatch this event.

```php
use Morpheus\Events\GuestTransferred;
use Morpheus\Guest;
use Morpheus\TransferCount;
use Morpheus\TransferReport;

$guest = Guest::random();
$report = TransferReport::transferred($guest, $user->id, [
    CartItem::class => new TransferCount(moved: 2, merged: 1),
]);

(new SendCartRestoredMail)->handle(new GuestTransferred($guest, $user, $report));
```
