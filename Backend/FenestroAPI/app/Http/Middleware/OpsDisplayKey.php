<?php

namespace App\Http\Middleware;

use App\Support\OpsDisplayAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Operations Dashboard TV access: the request must carry a live TV session token (header X-Display-Session),
 * opened with the current display key via POST /api/display/session. Nothing else is accepted — not the raw key,
 * not an admin or partner login token, not a partner access code. Missing / unknown / ended session → 401.
 * Responses are marked no-store.
 */
class OpsDisplayKey
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! OpsDisplayAccess::sessionValid((string) $request->header('X-Display-Session', ''))) {
            return response()->json(['message' => 'This TV is not signed in, or its access has ended. Enter the display access key.'], 401)
                ->header('Cache-Control', 'no-store, private');
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
