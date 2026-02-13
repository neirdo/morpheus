<?php

namespace Morpheus\Http;

use Illuminate\Contracts\Cookie\Factory as CookieFactory;
use Illuminate\Http\Request;
use Morpheus\Contracts\GuestIdentifier;
use Morpheus\Guest;
use Symfony\Component\HttpFoundation\Response;
use WeakMap;

final readonly class HeaderCookieIdentifier implements GuestIdentifier
{
    private const string NO_GUEST = '';

    /** @var WeakMap<Request, GuestTransport> */
    private WeakMap $transports;

    /**
     * @internal Built by the container from the morpheus and session config.
     */
    public function __construct(
        private CookieFactory $cookies,
        private GuestTokens $tokens,
        private ?string $header,
        private ?string $cookie,
        private int $cookieLifetime,
        private bool $partitioned,
    ) {
        $this->transports = new WeakMap;
    }

    public function read(Request $request): ?Guest
    {
        $headerGuest = $this->headerGuest($request);
        $guest = $headerGuest ?? $this->cookieGuest($request);

        // A cookie fallback must stay HttpOnly even if the request also sent an empty header.
        $this->transports[$request] = match (true) {
            $headerGuest !== null, $this->cookie === null => GuestTransport::Header,
            $guest !== null => GuestTransport::Cookie,
            $this->header !== null && $request->headers->has($this->header) => GuestTransport::Header,
            default => GuestTransport::Cookie,
        };

        return $guest;
    }

    public function attach(Request $request, Response $response, Guest $guest): void
    {
        if ($this->answersInHeader($request)) {
            $response->headers->set($this->header, $this->tokens->issue($guest, GuestTransport::Header));
        } elseif ($this->cookie !== null) {
            $token = $this->tokens->issue($guest, GuestTransport::Cookie);
            $cookie = $this->cookies->make($this->cookie, $token, $this->cookieLifetime);
            $response->headers->setCookie($cookie->withPartitioned($this->partitioned));
        }

        self::preventCaching($response);
    }

    /**
     * A cookie that holds the guest is expired even for a header client, so
     * it can't bring the guest back. One that holds another guest is left alone.
     */
    public function forget(Request $request, Response $response, Guest $guest): void
    {
        if ($this->answersInHeader($request)) {
            $response->headers->set($this->header, self::NO_GUEST);
        }

        if ($this->cookie !== null && $guest->is($this->cookieGuest($request))) {
            // A partitioned cookie is only deleted by a Set-Cookie that is partitioned too.
            $response->headers->setCookie($this->cookies->forget($this->cookie)->withPartitioned($this->partitioned));
        }

        self::preventCaching($response);
    }

    private static function preventCaching(Response $response): void
    {
        $response->setPrivate();
        $response->headers->removeCacheControlDirective('s-maxage');
        $response->headers->addCacheControlDirective('no-store');
    }

    /**
     * @phpstan-assert-if-true !null $this->header
     */
    private function answersInHeader(Request $request): bool
    {
        return $this->header !== null && ($this->cookie === null || ($this->transports[$request] ?? null) === GuestTransport::Header);
    }

    private function headerGuest(Request $request): ?Guest
    {
        return $this->header === null ? null : $this->tokens->read($request->header($this->header), GuestTransport::Header);
    }

    private function cookieGuest(Request $request): ?Guest
    {
        return $this->cookie === null ? null : $this->tokens->read($request->cookie($this->cookie), GuestTransport::Cookie);
    }
}
