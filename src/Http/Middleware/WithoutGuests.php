<?php

namespace Morpheus\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Morpheus\Identity\VisitorState;
use Symfony\Component\HttpFoundation\Response;

/**
 * For routes, such as admin panels, whose visitors aren't guests: no guest is
 * created and new records get no guest ID. A guest ID the client sends is left alone.
 */
final readonly class WithoutGuests
{
    public function __construct(
        private VisitorState $visitor,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->visitor->disableGuests();

        return $next($request);
    }
}
