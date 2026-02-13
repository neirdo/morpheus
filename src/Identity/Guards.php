<?php

namespace Morpheus\Identity;

use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\StatefulGuard;
use Morpheus\Ownership\ModelOwnership;

/**
 * The configured guards the app defines, in order.
 *
 * @internal
 */
final readonly class Guards
{
    /** @var list<string> */
    private array $names;

    /**
     * @param  list<string>  $configured
     * @param  array<array-key, mixed>  $definitions
     */
    public function __construct(
        private AuthManager $auth,
        array $configured,
        private array $definitions,
        private ?string $defaultGuard,
    ) {
        $this->names = array_values(array_filter($configured, $this->defines(...)));
    }

    public function user(): ?Authenticatable
    {
        return $this->firstGuardWithUser()?->user();
    }

    /**
     * The user, if they came with a token: session logins fire Login events,
     * and a session user set without one, as by impersonation, isn't a login.
     * Sanctum's guard also returns the session's user, so a user any session
     * guard holds doesn't count either.
     */
    public function tokenUser(): ?Authenticatable
    {
        $guard = $this->firstGuardWithUser();

        if ($guard === null || $guard instanceof StatefulGuard) {
            return null;
        }

        $user = $guard->user();

        return $user === null || $this->sessionHolds($user) ? null : $user;
    }

    /**
     * The user on the guard, if it's one of the configured guards and the
     * user's auth identifier is $id.
     */
    public function userOn(string $guard, mixed $id): ?Authenticatable
    {
        $user = $this->includes($guard) ? $this->auth->guard($guard)->user() : null;

        return $user !== null && ModelOwnership::sameId($user->getAuthIdentifier(), $id) ? $user : null;
    }

    public function includes(string $guard): bool
    {
        return in_array($guard, $this->names, true);
    }

    public function first(): ?string
    {
        return $this->names[0] ?? null;
    }

    public function retrieveUser(string $guard, string $id): ?Authenticatable
    {
        $provider = $this->providerOf($guard) ?? $this->providerOf($this->defaultGuard);

        return $this->auth->createUserProvider($provider)?->retrieveById($id);
    }

    private function firstGuardWithUser(): ?Guard
    {
        foreach ($this->names as $name) {
            $guard = $this->auth->guard($name);

            if ($guard->user() !== null) {
                return $guard;
            }
        }

        return null;
    }

    private function sessionHolds(Authenticatable $user): bool
    {
        foreach ($this->definitions as $name => $definition) {
            if (! is_string($name) || ! is_array($definition) || ($definition['driver'] ?? null) !== 'session') {
                continue;
            }

            $guard = $this->auth->guard($name);

            if ($guard->hasUser() && ModelOwnership::sameId($guard->user()?->getAuthIdentifier(), $user->getAuthIdentifier())) {
                return true;
            }
        }

        return false;
    }

    private function defines(string $guard): bool
    {
        return array_key_exists($guard, $this->definitions);
    }

    private function providerOf(?string $guard): ?string
    {
        if ($guard === null) {
            return null;
        }

        $definition = $this->definitions[$guard] ?? null;

        if (! is_array($definition) || ! is_string($definition['provider'] ?? null)) {
            return null;
        }

        return $definition['provider'];
    }
}
