<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Written Off workflow (2026-11-12): the existing om_orders.written_off flag stays the
 * financial status; these columns keep the audit record of the write-off itself.
 * Payments, refunds and the invoice fields are never changed by a write-off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('om_orders', function (Blueprint $table) {
            $table->decimal('written_off_amount', 14, 2)->nullable()->after('written_off'); // balance waived when the admin confirmed
            $table->timestamp('written_off_at')->nullable()->after('written_off_amount');
            $table->foreignId('written_off_by')->nullable()->after('written_off_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('om_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('written_off_by');
            $table->dropColumn(['written_off_amount', 'written_off_at']);
        });
    }
};
