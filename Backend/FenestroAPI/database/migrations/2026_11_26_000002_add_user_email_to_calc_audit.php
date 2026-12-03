<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calculation audit (2026-11-26): also record the signed-in Super Admin's email with every change, so a record such as
 * a deleted partner-percentage set names who did it even if the account is renamed later. Existing rows keep null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calc_audit', function (Blueprint $t) {
            $t->string('user_email', 190)->nullable()->after('user_name');
        });
    }

    public function down(): void
    {
        Schema::table('calc_audit', function (Blueprint $t) {
            $t->dropColumn('user_email');
        });
    }
};
