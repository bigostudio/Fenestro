<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Action Hub → Team contacts: Delete moves a person to "Team contact history" instead of erasing them
 * (requested 2026-11-18). deleted_at marks the deleted (history) entries; Restore clears it, so the original
 * name and number come back. Actions keep the person's name (action_hub_actions.assigned_to) and their
 * history either way. Existing rows stay active. Down drops only the two new columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('action_hub_assignees', function (Blueprint $table) {
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->after('updated_by')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('action_hub_assignees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropSoftDeletes();
        });
    }
};
