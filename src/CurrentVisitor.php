<?php

namespace Morpheus;

use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;
use Morpheus\Events\GuestCreated;
use Morpheus\Identity\Guards;
use Morpheus\Identity\VisitorState;

/**
 * The visitor of the current request or job. Inject it where you'd use the
 * Morpheus facade. Not final, so the facade can be mocked.
 */
class CurrentVisitor
{
    public function __construct(
        private readonly VisitorState $state,
        private readonly Guards $guards,
    ) {}

    /**
     * The guest the client sent, or the one created during this request.
     */
    public function guest(): ?Guest
    {
        return $this->state->guest();
    }

    /**
     * The current guest, created if needed. Null for logged-in users, outside
     * the IdentifyGuest middleware, and under the WithoutGuests middleware.
     *
     * @throws LogicException when a guest would be created after the response
     *                        was handed to the client, as in a streamed response
     */
    public function ensureGuest(): ?Guest
    {
        if (! $this->state->isIdentified() || $this->state->guestsDisabled() || $this->user() !== null) {
            return null;
        }

        return $this->guest() ?? $this->createGuest();
    }

    /**
     * Stop recognizing the current guest; the response tells the client to drop its ID.
     * Its records stay.
     */
    public function forgetGuest(): void
    {
        $this->state->forgetGuest();
    }

    /**
     * The logged-in user on the first configured guard that has one. Other
     * guards are ignored, so an admin is never mistaken for a customer.
     */
    public function user(): ?Authenticatable
    {
        return $this->guards->user();
    }

    /**
     * The logged-in user, else the current guest. Never creates a guest.
     */
    public function owner(): Authenticatable|Guest|null
    {
        return $this->user() ?? $this->guest();
    }

    private function createGuest(): Guest
    {
        if ($this->state->clientSynced()) {
            throw new LogicException("The response has gone to the client, so a new guest's ID can't reach it. Call Morpheus::ensureGuest() before returning a streamed response.");
        }

        $guest = Guest::random();
        $this->state->setGuest($guest);
        event(new GuestCreated($guest));

        return $guest;
    }
}
