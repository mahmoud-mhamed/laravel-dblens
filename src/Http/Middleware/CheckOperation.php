<?php

namespace MahmoudMhamed\DbLens\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use MahmoudMhamed\DbLens\Support\Access;
use Symfony\Component\HttpFoundation\Response;

/** Rejects the request unless the user may do every listed operation on the route's connection. */
class CheckOperation
{
    public function handle(Request $request, Closure $next, string ...$operations): Response
    {
        $access = Access::on($request->route('connection'));
        foreach ($operations as $operation) {
            abort_unless($access->allows($operation), 403, "DbLens: you may not use [{$operation}] on this connection.");
        }

        return $next($request);
    }
}
