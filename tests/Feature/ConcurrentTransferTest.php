<?php

namespace Morpheus\Tests\Feature;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Morpheus\Exceptions\TransferFailed;
use Morpheus\Merge;
use Morpheus\Tests\Fixtures\CartItem;
use Morpheus\Tests\TestCase;
use Morpheus\TransferRules;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Throwable;

#[RequiresPhpExtension('pcntl')]
class ConcurrentTransferTest extends TestCase
{
    private string $directory;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->directory = sys_get_temp_dir().'/morpheus-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);

        if ($app['config']->get('database.connections.testing.driver') === 'sqlite') {
            touch($this->directory.'/db.sqlite');
            $app['config']->set('database.connections.testing.database', $this->directory.'/db.sqlite');
        }

        $app['config']->set('morpheus.models', [CartItem::class]);
        $app['config']->set('morpheus.lock_store', 'file');
        $app['config']->set('morpheus.lock_wait_seconds', 0);
        $app['config']->set('cache.stores.file.lock_path', $this->directory);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function test_two_users_cannot_claim_the_same_guest(): void
    {
        $first = $this->user();
        $second = $this->user();
        CartItem::create(['guest_id' => self::GUEST]);

        $this->compete(fn () => $this->transfer($first), fn () => $this->transfer($second));

        $this->assertSame($first->id, CartItem::sole()->user_id);
    }

    public function test_competing_merges_for_one_user_keep_both_contributions(): void
    {
        $user = $this->user();
        $this->rules(CartItem::class, fn (TransferRules $rules) => $rules->uniqueBy('product_id')->merge(['quantity' => Merge::Sum]));
        CartItem::create(['user_id' => $user->id, 'product_id' => 1, 'quantity' => 2]);
        CartItem::create(['guest_id' => self::GUEST, 'product_id' => 1, 'quantity' => 3]);
        CartItem::create(['guest_id' => self::OTHER_GUEST, 'product_id' => 1, 'quantity' => 5]);

        $this->compete(fn () => $this->transfer($user), fn () => $this->transfer($user, self::OTHER_GUEST));

        $this->assertSame(10, CartItem::ownedByUser($user)->sole()->quantity);
        $this->assertSame(1, CartItem::count());
    }

    private function compete(Closure $first, Closure $second): void
    {
        DB::disconnect();
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_timeout($parent, 15);
        stream_set_timeout($child, 15);
        $pid = pcntl_fork();

        if ($pid === 0) {
            fclose($parent);

            try {
                if (fgets($child) !== "start\n") {
                    exit(1);
                }

                try {
                    $second();
                    exit(1);
                } catch (TransferFailed $failure) {
                    if (! $failure->getPrevious() instanceof LockTimeoutException) {
                        throw $failure;
                    }
                }

                fwrite($child, "blocked\n");
                if (fgets($child) !== "committed\n") {
                    exit(1);
                }

                $second();
                exit(0);
            } catch (Throwable $failure) {
                fwrite(STDERR, (string) $failure);
                exit(1);
            }
        }

        $this->assertGreaterThan(0, $pid);
        fclose($child);

        try {
            DB::transaction(function () use ($first, $parent) {
                $first();
                fwrite($parent, "start\n");
                $this->assertSame("blocked\n", fgets($parent));
            });

            fwrite($parent, "committed\n");
        } finally {
            fclose($parent);
            pcntl_waitpid($pid, $status);
        }

        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
    }
}
