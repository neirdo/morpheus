<?php

namespace Morpheus\Transfer;

use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Auth\Authenticatable;
use Morpheus\Exceptions\TransferFailed;
use Morpheus\Guest;
use Morpheus\Identity\Guards;
use Morpheus\Identity\VisitorState;

/**
 * Transfers the current guest to the user who logs in. Inside a transaction,
 * such as a registration's, the transfer waits for it to commit: a rollback
 * would otherwise undo it only on the transaction's connection, and leave
 * records with a user that was never saved. A failed transfer is reported,
 * and the guest kept for the next try.
 *
 * @internal
 */
final readonly class AutoTransfer
{
    public function __construct(
        private VisitorState $visitor,
        private Guards $guards,
        private OpenTransactions $openTransactions,
        private bool $enabled,
    ) {}

    public function handle(Login $event): void
    {
        if ($this->guards->includes($event->guard)) {
            $this->transferLogin($event->guard, $event->user);
        }
    }

    /**
     * Transfers a guest who arrives after their user logged in: with a token,
     * which fires no Login, or after a session login that couldn't finish
     * within its own request. The user is already saved, so the transfer
     * needn't wait for the app's transaction; but while that is open, the
     * client keeps the guest ID, and the next request confirms the transfer.
     */
    public function catchUp(): void
    {
        if (! $this->applies()) {
            return;
        }

        $guest = $this->visitor->guest();

        if ($guest === null) {
            return;
        }

        $tokenUser = $this->guards->tokenUser();
        $pendingLogin = $this->visitor->pullPendingLogin();

        if ($tokenUser !== null) {
            $this->transfer($guest, $tokenUser);
        } elseif ($pendingLogin !== null) {
            $user = $this->guards->userOn($pendingLogin['guard'], $pendingLogin['user_id']);

            if ($user !== null) {
                $this->transfer($guest, $user);
                $this->rememberUntilCommitted($pendingLogin['guard'], $user);
            }
        }
    }

    /**
     * A login that comes without a guest, or whose transfer waits for a
     * commit, is remembered: the next request that sends a guest ID finishes it.
     */
    private function transferLogin(string $guard, Authenticatable $user): void
    {
        if (! $this->applies()) {
            return;
        }

        $guest = $this->visitor->guest();

        if ($guest === null) {
            $this->visitor->rememberPendingLogin($guard, $user);

            return;
        }

        $this->rememberUntilCommitted($guard, $user);
        $this->openTransactions->whenEnded($this->openTransactions->connections(), fn () => $this->transfer($guest, $user));
    }

    private function rememberUntilCommitted(string $guard, Authenticatable $user): void
    {
        if ($this->openTransactions->connections() !== []) {
            $this->visitor->rememberPendingLogin($guard, $user);
        }
    }

    private function transfer(Guest $guest, Authenticatable $user): void
    {
        try {
            $guest->transferTo($user);
        } catch (TransferFailed $e) {
            report($e);
        }
    }

    private function applies(): bool
    {
        return $this->enabled && ! $this->visitor->guestsDisabled();
    }
}
