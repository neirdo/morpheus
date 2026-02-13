<?php

namespace Morpheus\Identity;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Morpheus\Guest;

/**
 * What Morpheus knows about the current visitor: kept on the request, which
 * a feature test replaces for each call, and in the session across requests.
 *
 * @internal
 */
final readonly class VisitorState
{
    private const string GUEST_ID = 'morpheus.guest_id';

    private const string GUESTS_DISABLED = 'morpheus.guests_disabled';

    private const string CLIENT_SYNCED = 'morpheus.client_synced';

    private const string PENDING_LOGIN = 'morpheus.pending_login';

    public function __construct(
        private Container $app,
    ) {}

    /**
     * The current guest, or none. Until IdentifyGuest first sets it, the
     * request has no guests at all.
     */
    public function setGuest(?Guest $guest): void
    {
        $this->request()->attributes->set(self::GUEST_ID, $guest?->id);
    }

    public function guest(): ?Guest
    {
        $id = $this->request()->attributes->get(self::GUEST_ID);

        return is_string($id) ? Guest::from($id) : null;
    }

    public function isIdentified(): bool
    {
        return $this->request()->attributes->has(self::GUEST_ID);
    }

    /**
     * Outside IdentifyGuest there is no guest to forget, and forgetting must
     * not let one be created.
     */
    public function forgetGuest(): void
    {
        if ($this->isIdentified()) {
            $this->setGuest(null);
        }
    }

    /**
     * A transferred guest owns nothing more, so it stops being current.
     */
    public function forgetTransferred(Guest $guest): void
    {
        if ($guest->is($this->guest())) {
            $this->setGuest(null);
        }
    }

    public function disableGuests(): void
    {
        $this->request()->attributes->set(self::GUESTS_DISABLED, true);
    }

    public function guestsDisabled(): bool
    {
        return $this->request()->attributes->getBoolean(self::GUESTS_DISABLED);
    }

    /**
     * The response has the client's guest ID: a guest created later can't reach it.
     */
    public function markClientSynced(): void
    {
        $this->request()->attributes->set(self::CLIENT_SYNCED, true);
    }

    public function clientSynced(): bool
    {
        return $this->request()->attributes->getBoolean(self::CLIENT_SYNCED);
    }

    /**
     * Once the request is over, code runs as it would outside IdentifyGuest,
     * as in a test after its HTTP call.
     */
    public function endRequest(): void
    {
        $this->request()->attributes->remove(self::GUEST_ID);
        $this->request()->attributes->remove(self::CLIENT_SYNCED);
    }

    /**
     * A login whose guest couldn't be transferred within its request: the
     * next request that sends a guest ID finishes it.
     */
    public function rememberPendingLogin(string $guard, Authenticatable $user): void
    {
        $request = $this->request();

        if ($request->hasSession()) {
            $request->session()->put(self::PENDING_LOGIN, ['guard' => $guard, 'user_id' => $user->getAuthIdentifier()]);
        }
    }

    /**
     * @return array{guard: string, user_id: mixed}|null
     */
    public function pullPendingLogin(): ?array
    {
        $request = $this->request();
        $login = $request->hasSession() ? $request->session()->pull(self::PENDING_LOGIN) : null;

        if (! is_array($login) || ! is_string($login['guard'] ?? null)) {
            return null;
        }

        return ['guard' => $login['guard'], 'user_id' => $login['user_id'] ?? null];
    }

    private function request(): Request
    {
        return $this->app->make('request');
    }
}
