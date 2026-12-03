<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Production Readiness & Control → PROFILE AVAILABLE (approved 2026-12-02): AWAITING DELIVERY is now saved as
 * ORDER GASKET FOR COLOR PROFILE (config/cns.php 'replace'). Orders that already had AWAITING DELIVERY in this
 * column are updated to the new value, as requested. Only the 'profile' key changes; every other status, the
 * order itself and its history are left exactly as they were. Nothing else (GLASS AVAILABLE etc.) is touched.
 */
return new class extends Migration
{
    private const FROM = 'AWAITING DELIVERY';

    private const TO = 'ORDER GASKET FOR COLOR PROFILE';

    public function up(): void
    {
        DB::table('om_orders')->select(['id', 'statuses'])->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                $statuses = json_decode((string) $row->statuses, true);
                if (! is_array($statuses) || ($statuses['profile'] ?? null) !== self::FROM) {
                    continue;
                }
                $statuses['profile'] = self::TO;
                // Only the statuses column; updated_at is left alone (this is a value mapping, not an edit).
                DB::table('om_orders')->where('id', $row->id)->update(['statuses' => json_encode($statuses)]);
            }
        });
    }

    /**
     * Not reversed automatically: after this migration, new selections are also saved as ORDER GASKET FOR COLOR
     * PROFILE, so the orders changed here can no longer be told apart. The database backup taken before the
     * migration holds the earlier values.
     */
    public function down(): void
    {
    }
};
