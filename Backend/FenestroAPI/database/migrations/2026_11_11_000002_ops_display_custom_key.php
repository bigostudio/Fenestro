<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → TV Display Access now uses an administrator-chosen key that can be shown again (Show / Hide):
 *  - ops_display_keys.key_encrypted: the key encrypted with APP_KEY (Laravel Crypt, AES-256 + MAC), for the
 *    Show option only. Access is still checked against the salted HMAC (key_hash), constant time.
 *    Keys set before this change have no encrypted copy (they were only ever hashed) — they keep working
 *    but cannot be shown; saving a key in Settings replaces them.
 *  - ops_display_settings (Enable / Disable) is removed with the Disable Display option.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ops_display_keys', function (Blueprint $table) {
            $table->text('key_encrypted')->nullable()->after('key_hash');
        });
        Schema::dropIfExists('ops_display_settings');
    }

    public function down(): void
    {
        Schema::table('ops_display_keys', function (Blueprint $table) {
            $table->dropColumn('key_encrypted');
        });
        Schema::create('ops_display_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(true);
            $table->string('updated_by', 255)->nullable();
            $table->timestamps();
        });
        DB::table('ops_display_settings')->insert(['enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
};
