<?php

namespace Morpheus\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class InTransaction
{
    public function handle(Request $request, Closure $next): Response
    {
        return DB::transaction(fn () => $next($request));
    }
}
