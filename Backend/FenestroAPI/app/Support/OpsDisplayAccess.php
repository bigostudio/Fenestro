<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Display access for the Operations Dashboard TV (/dashboard/display), managed by administrators in
 * Settings → TV Display Access:
 *
 *  - one active key at a time, chosen by the administrator (Save / Update Key); saving a new key or revoking
 *    it takes effect on the TV's next request (at most a minute later; immediately on reload);
 *  - checked against a salted HMAC (APP_KEY) in constant time; an encrypted copy (Crypt, APP_KEY) is kept only
 *    so an administrator can Show it again — it is decrypted only on that explicit admin request;
 *  - never written to logs; never part of the status response or frontend code;
 *  - the key only opens GET /api/display/operations (read-only); never an admin or partner session.
 */
final class OpsDisplayAccess
{
    public const MIN_LENGTH = 8;
    public const MAX_LENGTH = 128;

    /** Last-used time is written at most this often (the TV asks about once a minute). */
    private const USED_EVERY_SECONDS = 300;

    public static function hash(string $salt, string $key): string
    {
        return hash_hmac('sha256', "ops-display-key|{$salt}|{$key}", (string) config('app.key'));
    }

    public static function active(): ?object
    {
        return DB::table('ops_display_keys')->whereNull('revoked_at')->orderByDesc('id')->first();
    }

    /** The active key row when $given is the active key (constant-time HMAC comparison), else null. */
    private static function matchKey(string $given): ?object
    {
        $active = self::active();
        if ($given === '' || ! $active || ! hash_equals($active->key_hash, self::hash($active->key_salt, $given))) {
            return null;
        }

        return $active;
    }

    // ── TV sessions ───────────────────────────────────────────────────────────────────────────────
    // Each visit of the TV page signs in with the key and gets an opaque token for that visit; only its SHA-256 is
    // stored, bound to the key. The page keeps the token in memory only (a refresh asks for the key again). A session
    // ends when the key is changed or revoked (key_id is no longer the active key), when the page has not checked in
    // for SESSION_IDLE_MINUTES (it checks every 15 s), or when the page signs out on leaving.

    public const SESSION_IDLE_MINUTES = 10;

    /** Open a TV session with the display key. Returns the token in clear ONCE, or null for a wrong key. */
    public static function openSession(string $key, ?string $userAgent): ?string
    {
        $active = self::matchKey($key);
        if (! $active) {
            return null;
        }
        // Sessions of visits that were closed or refreshed without signing out.
        DB::table('ops_display_sessions')->where('last_seen_at', '<', now()->subMinutes(self::SESSION_IDLE_MINUTES))->delete();
        $token = bin2hex(random_bytes(32));
        DB::table('ops_display_sessions')->insert([
            'key_id' => $active->id, 'token_hash' => hash('sha256', $token), 'user_agent' => $userAgent ? mb_substr($userAgent, 0, 255) : null,
            'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        self::touchKey($active);

        return $token;
    }

    /** True while $token belongs to a live session of the ACTIVE key. */
    public static function sessionValid(string $token): bool
    {
        if (! preg_match('/^[0-9a-f]{64}$/', $token)) {
            return false;
        }
        $active = self::active();
        $s = $active ? DB::table('ops_display_sessions')->where('token_hash', hash('sha256', $token))->first() : null;
        if (! $s || (int) $s->key_id !== (int) $active->id) {
            return false;
        }
        if ($s->last_seen_at && Carbon::parse($s->last_seen_at)->lt(now()->subMinutes(self::SESSION_IDLE_MINUTES))) {
            DB::table('ops_display_sessions')->where('id', $s->id)->delete();

            return false;
        }
        if (! $s->last_seen_at || Carbon::parse($s->last_seen_at)->lt(now()->subMinute())) {
            DB::table('ops_display_sessions')->where('id', $s->id)->update(['last_seen_at' => now()]);
            self::touchKey($active);
        }

        return true;
    }

    public static function closeSession(string $token): void
    {
        DB::table('ops_display_sessions')->where('token_hash', hash('sha256', $token))->delete();
    }

    private static function touchKey(object $active): void
    {
        if (! $active->last_used_at || Carbon::parse($active->last_used_at)->lt(now()->subSeconds(self::USED_EVERY_SECONDS))) {
            DB::table('ops_display_keys')->where('id', $active->id)->update(['last_used_at' => now()]);
        }
    }

    /** Why a key is refused, or null when it is acceptable. Sent in a request header, so printable ASCII, no spaces. */
    public static function problem(string $key): ?string
    {
        if (strlen($key) < self::MIN_LENGTH || strlen($key) > self::MAX_LENGTH) {
            return 'The key must be '.self::MIN_LENGTH.' to '.self::MAX_LENGTH.' characters long.';
        }
        if (! preg_match('/^[\x21-\x7E]+$/', $key)) {
            return 'Use letters, digits and symbols only — no spaces or accented characters.';
        }

        return null;
    }

    /** Make $key the display key, replacing the current one (which stops working at once). */
    public static function set(string $key, string $by): int
    {
        if ($p = self::problem($key)) {
            throw new InvalidArgumentException($p);
        }

        return DB::transaction(function () use ($key, $by) {
            self::revokeActive('replaced', $by);
            $salt = bin2hex(random_bytes(16));

            return DB::table('ops_display_keys')->insertGetId([
                'key_salt' => $salt, 'key_hash' => self::hash($salt, $key), 'key_encrypted' => Crypt::encryptString($key),
                'created_by' => mb_substr($by, 0, 255), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /** The active key in clear, for an administrator's explicit Show request; null if none / not shown-able. */
    public static function reveal(): ?string
    {
        $active = self::active();
        if (! $active || ! $active->key_encrypted) {
            return null;
        }
        try {
            return Crypt::decryptString($active->key_encrypted);
        } catch (DecryptException) {
            return null; // APP_KEY changed: the key still works for the TV only if it was re-saved
        }
    }

    public static function revokeActive(string $reason, ?string $by = null): int
    {
        // Every TV session ends with its key (they would no longer validate anyway; this removes them).
        DB::table('ops_display_sessions')->delete();

        return DB::table('ops_display_keys')->whereNull('revoked_at')->update([
            'revoked_at' => now(), 'revoked_reason' => $reason, 'revoked_by' => $by ? mb_substr($by, 0, 255) : null, 'updated_at' => now(),
        ]);
    }

    /** Status for administrators — never the key, its hash, salt or encrypted copy. */
    public static function status(): array
    {
        $active = self::active();
        $last = DB::table('ops_display_keys')->orderByDesc('id')->first(['revoked_at', 'revoked_reason', 'revoked_by']);
        $iso = fn (?string $v) => $v === null ? null : Carbon::parse($v, (string) config('app.timezone'))->utc()->toIso8601ZuluString();

        return [
            'active' => (bool) $active,
            // TVs signed in with the current key and seen in the last 10 minutes.
            'connected_tvs' => $active ? DB::table('ops_display_sessions')->where('key_id', $active->id)->where('last_seen_at', '>=', now()->subMinutes(10))->count() : 0,
            'current' => $active ? [
                'created_by' => $active->created_by, 'created_at' => $iso($active->created_at), 'last_used_at' => $iso($active->last_used_at),
                'can_show' => (bool) $active->key_encrypted,
            ] : null,
            'last_revoked' => $last && $last->revoked_at ? ['revoked_at' => $iso($last->revoked_at), 'reason' => $last->revoked_reason, 'revoked_by' => $last->revoked_by] : null,
            'display_path' => '/dashboard/display',
            'min_length' => self::MIN_LENGTH,
        ];
    }
}
