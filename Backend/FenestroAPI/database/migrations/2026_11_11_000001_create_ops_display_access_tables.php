<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operations Dashboard TV (/dashboard/display): display access managed by administrators in
 * Settings → TV Display Access (App\Support\OpsDisplayAccess), replacing the .env-only OPS_DISPLAY_KEY.
 *
 *  - ops_display_keys: one row per key ever issued; at most one active (revoked_at null). Only a salted
 *    HMAC of the key is stored (keyed with APP_KEY). Revoked rows stay as the audit trail.
 *  - ops_display_settings: one row; enabled = the display may be shown (switching it off keeps the key,
 *    so the TV resumes when it is switched on again).
 *
 * A key already configured in .env (OPS_DISPLAY_KEY) is carried over once, hashed, so a TV that is already
 * connected keeps working until an administrator generates a new key or revokes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ops_display_keys', function (Blueprint $table) {
            $table->id();
            $table->string('key_salt', 32);
            $table->string('key_hash', 64);
            $table->string('created_by', 255)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 40)->nullable(); // replaced | revoked_by_admin
            $table->string('revoked_by', 255)->nullable();
            $table->timestamps();

            $table->index('revoked_at');
        });

        Schema::create('ops_display_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(true);
            $table->string('updated_by', 255)->nullable();
            $table->timestamps();
        });
        DB::table('ops_display_settings')->insert(['enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        $legacy = (string) env('OPS_DISPLAY_KEY', '');
        if (strlen($legacy) >= 32) {
            $salt = bin2hex(random_bytes(16));
            DB::table('ops_display_keys')->insert([
                'key_salt' => $salt,
                'key_hash' => hash_hmac('sha256', "ops-display-key|{$salt}|{$legacy}", (string) config('app.key')),
                'created_by' => 'Carried over from .env',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_display_keys');
        Schema::dropIfExists('ops_display_settings');
    }
};
