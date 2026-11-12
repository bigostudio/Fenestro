<?php

namespace App\Http\Controllers\Display;

use App\Http\Controllers\Controller;
use App\Support\OperationsDisplay;
use App\Support\OpsDisplayAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Operations Dashboard TV (/dashboard/display) — read-only.
 *  POST   /api/display/session    {key}  sign the TV in once with the display key → opaque session token (shown once)
 *  GET    /api/display/session           is this TV's session still live? (cheap check, every 15 s)
 *  DELETE /api/display/session           sign this TV out
 *  GET    /api/display/operations        the dashboard data (live session required)
 */
class OperationsDisplayController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => OperationsDisplay::build()]);
    }

    public function open(Request $request): JsonResponse
    {
        $key = (string) ($request->input('key') ?? '');
        $token = strlen($key) <= OpsDisplayAccess::MAX_LENGTH ? OpsDisplayAccess::openSession($key, $request->userAgent()) : null;
        if (! $token) {
            return response()->json(['message' => 'That display access key is not valid.'], 401)->header('Cache-Control', 'no-store, private');
        }

        return response()->json(['session' => $token], 201)->header('Cache-Control', 'no-store, private');
    }

    public function check(): JsonResponse
    {
        return response()->json(['ok' => true]);
    }

    public function close(Request $request): JsonResponse
    {
        OpsDisplayAccess::closeSession((string) $request->header('X-Display-Session', ''));

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store, private');
    }
}
