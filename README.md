<p align="center">
  <img src="https://raw.githubusercontent.com/neirdo/morpheus/main/art/banner.png" alt="Morpheus: the red pill for your guest data" width="100%">
</p>

<p align="center">
  <a href="https://github.com/neirdo/morpheus/actions/workflows/tests.yml"><img alt="Tests" src="https://img.shields.io/github/actions/workflow/status/neirdo/morpheus/tests.yml?branch=main&amp;style=flat&amp;label=Tests&amp;labelColor=161b22&amp;logo=githubactions"></a>
  <img alt="PHP 8.3+" src="https://img.shields.io/badge/PHP%208.3%2B-161b22?style=flat&amp;logo=php">
  <img alt="Laravel 12.40+ and 13" src="https://img.shields.io/badge/Laravel%2012.40%2B%20%7C%2013-161b22?style=flat&amp;logo=laravel">
  <a href="https://github.com/neirdo/morpheus/blob/main/LICENSE"><img alt="MIT License" src="https://img.shields.io/badge/MIT%20License-161b22?style=flat&amp;logo=opensourceinitiative"></a>
</p>

Morpheus moves a guest’s cart, drafts or wishlist into their Laravel account when they log in. You decide how to merge duplicates.

## Installation

```bash
composer require neirdo/morpheus
```

Requires PHP 8.3+ and Laravel 12.40+ or 13. See [supported databases](https://github.com/neirdo/morpheus/blob/main/docs/databases.md).

## Quick start

Start with a `cart_items` table that has a nullable `user_id`, a `product_id` and a `quantity`. Add the indexed guest ID in a migration.

```php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

Schema::table('cart_items', function (Blueprint $table) {
    $table->guestId();
});
```

Add `HasGuestOwnership` to `app/Models/CartItem.php`. The optional `transferRules()` method combines quantities for the same product at login. Leave it out to move each record as it is.

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Morpheus\HasGuestOwnership;
use Morpheus\Merge;
use Morpheus\TransferRules;

class CartItem extends Model
{
    use HasGuestOwnership;

    protected $fillable = ['product_id', 'quantity'];

    public function transferRules(TransferRules $rules): void
    {
        $rules->uniqueBy('product_id')->merge(['quantity' => Merge::Sum]);
    }
}
```

Create and query items in your controller the same way for guests and signed-in users.

```php
use App\Models\CartItem;

CartItem::create(['product_id' => 7, 'quantity' => 2]);

$cart = CartItem::ownedByCurrentOwner()->get();
```

In a browser, on the first guest write, Morpheus sets an encrypted HttpOnly cookie. If the account already has one bag of product 7, logging in leaves one cart line with three bags.

**Check ownership on individual routes too.** Use `CartItem::ownedByCurrentOwner()->findOrFail($id)` or a [policy](https://github.com/neirdo/morpheus/blob/main/docs/models.md#authorization). Default route model binding alone does not check ownership.

Building a [mobile app or cross-domain SPA](https://github.com/neirdo/morpheus/blob/main/docs/guests.md#api-clients-and-mobile-apps)? Send an empty `X-Guest-Token` header on the first request and keep the latest token Morpheus returns.

## Common methods

### Identify the visitor

```php
use Morpheus\Facades\Morpheus;

$guest = Morpheus::guest(); // Current guest, or null
$user = Morpheus::user();   // Signed-in user, or null
$owner = Morpheus::owner(); // User first, then guest, or null
```

These lookups never create a guest. Use `Morpheus::ensureGuest()` to start one before the first write, or `Morpheus::forgetGuest()` to clear the current guest without deleting their records.

### Find records by owner

```php
CartItem::ownedByCurrentOwner()->get(); // The current visitor’s cart
CartItem::ownedByGuest($guest)->get();  // Items this guest still owns
CartItem::ownedByUser($user)->get();    // Items owned by the user or their team
CartItem::ownedByAnyGuest()->get();     // All unclaimed guest items

$item->isOwnedByCurrentOwner();         // Does this item belong to the visitor?
```

### Preview or transfer by hand

Login transfers are automatic by default. If your app asks for confirmation, set `auto_transfer` to `false`. With a guest and a signed-in user, preview the cart before asking.

```php
$preview = $guest->previewTransferTo($user);
$cartItems = $preview->forModel(CartItem::class)->total();
```

After confirmation, `$guest->transferTo($user)` transfers **all configured models** and returns a [report](https://github.com/neirdo/morpheus/blob/main/docs/transfers.md#the-report).

## Documentation

| Guide | Topics |
| --- | --- |
| 🗂️&nbsp;[Models](https://github.com/neirdo/morpheus/blob/main/docs/models.md) | Ownership, queries and authorization |
| 🔀&nbsp;[Transfer&nbsp;rules](https://github.com/neirdo/morpheus/blob/main/docs/rules.md) | Merge duplicates or write a custom handler |
| 📖&nbsp;[Recipes](https://github.com/neirdo/morpheus/blob/main/docs/recipes.md) | Carts, drafts, teams and tenant examples |
| 🧭&nbsp;[Guests](https://github.com/neirdo/morpheus/blob/main/docs/guests.md) | Cookies, mobile apps and SPAs |
| ⚡&nbsp;[Transfers](https://github.com/neirdo/morpheus/blob/main/docs/transfers.md) | Login, previews, retries and the CLI |
| 🧩&nbsp;[Customizing](https://github.com/neirdo/morpheus/blob/main/docs/customizing.md) | Middleware, admin panels and custom identifiers |
| ⚙️&nbsp;[Configuration](https://github.com/neirdo/morpheus/blob/main/docs/configuration.md) | Options and defaults |
| 🧪&nbsp;[Testing](https://github.com/neirdo/morpheus/blob/main/docs/testing.md) | Simulate guests and verify transfers |
| 🛡️&nbsp;[Security](https://github.com/neirdo/morpheus/blob/main/docs/security.md) | Protect guest data and credentials |
| ✅&nbsp;[Guarantees](https://github.com/neirdo/morpheus/blob/main/docs/guarantees.md) | Transactions and concurrent transfers |
| 🗄️&nbsp;[Databases](https://github.com/neirdo/morpheus/blob/main/docs/databases.md) | SQL, MongoDB and multiple connections |
| 🚀&nbsp;[Performance](https://github.com/neirdo/morpheus/blob/main/docs/performance.md) | Indexes, query counts and benchmarks |

## License

MIT. See [LICENSE](https://github.com/neirdo/morpheus/blob/main/LICENSE).
