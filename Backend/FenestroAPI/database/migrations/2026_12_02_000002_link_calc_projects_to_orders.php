<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice & Quotation → Calculation linked to the Analytics projects (approved 2026-12-02).
 *
 * The projects shown in Analytics are the Customer & Orders records (om_orders). A Calculation project now points at
 * one of them (calc_projects.order_id). The column is unique, so the same Analytics project can never get two
 * calculations, even when two admins start one at the same moment. Months, finalized snapshots and audit history
 * stay on calc_projects exactly as before — nothing is moved, copied or deleted.
 *
 * Existing Calculation projects are linked only when the match is unambiguous: exactly one order whose Project ID
 * equals the calculation's reference, or (if none) exactly one order whose project name equals the calculation's
 * name (case and spacing ignored), and that order is not linked yet. Anything else stays unlinked and keeps working
 * as before; it can be linked by hand from the Calculation page.
 * If the order is ever deleted, the calculation is kept and simply becomes unlinked (nullOnDelete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calc_projects', function (Blueprint $t) {
            $t->foreignId('order_id')->nullable()->after('id')->constrained('om_orders')->nullOnDelete();
            $t->unique('order_id');
        });

        $norm = fn ($s) => mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $s)));
        $orders = DB::table('om_orders')->get(['id', 'code', 'project']);
        $taken = [];
        foreach (DB::table('calc_projects')->orderBy('id')->get(['id', 'name', 'reference']) as $p) {
            $byCode = $p->reference ? $orders->filter(fn ($o) => strcasecmp($o->code, trim($p->reference)) === 0) : collect();
            $match = $byCode->count() === 1 ? $byCode : ($byCode->isEmpty() ? $orders->filter(fn ($o) => $norm($o->project) === $norm($p->name)) : collect());
            $order = $match->count() === 1 ? $match->first() : null;
            if ($order && ! isset($taken[$order->id])) {
                $taken[$order->id] = true;
                DB::table('calc_projects')->where('id', $p->id)->update(['order_id' => $order->id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('calc_projects', function (Blueprint $t) {
            $t->dropUnique(['order_id']);
            $t->dropConstrainedForeignId('order_id');
        });
    }
};
