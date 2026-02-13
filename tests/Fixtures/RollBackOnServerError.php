<?php

namespace Morpheus\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wraps the request in a transaction that a server error rolls back after
 * the response is made, as some apps do.
 */
class RollBackOnServerError
{
    public function handle(Request $request, Closure $next): Response
    {
        DB::beginTransaction();
        $response = $next($request);
        $response->isServerError() ? DB::rollBack() : DB::commit();

        return $response;
    }
}
