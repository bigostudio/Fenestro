<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Invoice & Quotation → Calculation is for the Super Admin only. Runs after `admin` (which has already checked the
 * admin login session, the active flag and the password version). Any other admin gets a plain 404, so the module's
 * existence is not revealed. The flag is read from the database on every request, so revoking it works immediately.
 */
class SuperAdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('api')->user();

        if (! $user || ! $user->isSuperAdmin()) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        return $next($request);
    }
}
