<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\OpsDisplayAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Settings → TV Display Access (administrators only) for the Operations Dashboard TV (/dashboard/display).
 *
 *  GET    status — never the key, its hash, salt or encrypted copy
 *  PUT    {"key": "..."} — save / update the administrator's chosen key; the previous key stops working
 *  GET    /key — the current key in clear, for the Show option (explicit request; audit-logged without the key)
 *  DELETE revoke the active key (every TV is disconnected until a new key is saved and entered)
 * Responses are marked no-store; log lines never contain the key.
 */
class OpsDisplayAccessController extends Controller
{
    public function show(): JsonResponse
    {
        return $this->noStore(response()->json(OpsDisplayAccess::status()));
    }

    public function update(Request $request): JsonResponse
    {
        $key = (string) $request->validate(['key' => 'required|string'])['key'];
        $replacing = (bool) OpsDisplayAccess::active();
        try {
            $id = OpsDisplayAccess::set($key, $this->by());
        } catch (InvalidArgumentException $e) {
            return $this->noStore(response()->json(['message' => $e->getMessage(), 'errors' => ['key' => [$e->getMessage()]]], 422));
        }
        Log::info('TV display access key '.($replacing ? 'updated' : 'saved'), ['by_user' => auth('api')->id(), 'key_id' => $id]);

        return $this->noStore(response()->json([
            'message' => $replacing ? 'Display key updated. The previous key no longer works — TVs must use the new key.' : 'Display key saved.',
            'status' => OpsDisplayAccess::status(),
        ]));
    }

    public function reveal(): JsonResponse
    {
        $key = OpsDisplayAccess::reveal();
        Log::info('TV display access key shown', ['by_user' => auth('api')->id(), 'shown' => $key !== null]);
        if ($key === null) {
            return $this->noStore(response()->json(['message' => OpsDisplayAccess::active()
                ? 'This key was set before keys could be shown again. Save a new key to be able to show it.'
                : 'There is no active display key.'], 404));
        }

        return $this->noStore(response()->json(['key' => $key]));
    }

    public function destroy(): JsonResponse
    {
        $n = OpsDisplayAccess::revokeActive('revoked_by_admin', $this->by());
        Log::info('TV display access key revoked', ['by_user' => auth('api')->id(), 'revoked' => $n]);

        return $this->noStore(response()->json([
            'message' => $n ? 'Display access revoked. Every TV is disconnected until a new key is saved and entered.' : 'There is no active display key.',
            'revoked' => $n > 0,
            'status' => OpsDisplayAccess::status(),
        ]));
    }

    private function by(): string
    {
        return (string) (auth('api')->user()?->name ?? 'admin');
    }

    private function noStore(JsonResponse $r): JsonResponse
    {
        return $r->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }
}
