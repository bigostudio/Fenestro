<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Action Hub "Assigned To" people with their contact number (requested 2026-11-18).
 *
 * Actions keep storing the person's NAME in action_hub_actions.assigned_to (unchanged), so every
 * existing action, filter, report and history entry keeps working. This table is seeded with the
 * seven names that config/action_hub.php listed, in the same order, without numbers; admins add the
 * numbers in Action Hub → Team contacts. Down drops only this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('action_hub_assignees', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->string('phone', 10)->nullable(); // 10-digit Indian mobile, digits only
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $now = now();
        foreach (array_values((array) config('action_hub.assignees', [])) as $i => $name) {
            DB::table('action_hub_assignees')->insert([
                'name' => $name, 'phone' => null, 'sort_order' => $i + 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('action_hub_assignees');
    }
};
