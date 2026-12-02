<?php

namespace Helori\LaravelMonitoring\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * The control tower sends "Authorization: Bearer <MONITORING_TOKEN>".
 * Without a configured token the API doesn't exist (404).
 */
class AuthenticateToken
{
    public function handle(Request $request, Closure $next)
    {
        $token = (string) config('monitoring.api.token');

        if($token === ''){
            abort(404);
        }

        if(!hash_equals($token, (string) $request->bearerToken())){
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
    }
}
