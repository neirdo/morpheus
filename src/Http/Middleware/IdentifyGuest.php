<?php

namespace Morpheus\Http\Middleware;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Morpheus\Contracts\GuestIdentifier;
use Morpheus\Guest;
use Morpheus\Identity\VisitorState;
use Morpheus\Transfer\AutoTransfer;
use Symfony\Component\HttpFoundation\Response;

final readonly class IdentifyGuest
{
    public function __construct(
        private GuestIdentifier $identifier,
        private VisitorState $visitor,
        private AutoTransfer $autoTransfer,
        private Application $app,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->visitor->isIdentified()) {
            return $next($request);
        }

        $sentGuest = $this->identifier->read($request);
        $this->visitor->setGuest($sentGuest);
        $this->autoTransfer->catchUp();

        $response = $next($request);
        $this->syncClient($request, $response, $sentGuest);

        return $response;
    }

    /**
     * A guest the client keeps sending is sent back, so its cookie lives on.
     */
    private function syncClient(Request $request, Response $response, ?Guest $sentGuest): void
    {
        $this->visitor->markClientSynced();
        // Registered after the request's own terminating callbacks, such as
        // after-response jobs, which still run as part of the request.
        $this->app->terminating($this->visitor->endRequest(...));

        if ($this->visitor->guestsDisabled()) {
            return;
        }

        $guest = $this->visitor->guest();

        if ($guest !== null) {
            $this->identifier->attach($request, $response, $guest);
        } elseif ($sentGuest !== null) {
            $this->identifier->forget($request, $response, $sentGuest);
        }
    }
}
