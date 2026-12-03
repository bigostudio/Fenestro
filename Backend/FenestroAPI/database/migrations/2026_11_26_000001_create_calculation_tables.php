<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice & Quotation → Calculation (2026-11-26). Super Admin only.
 *
 * Money is stored in integer paise, SFT in hundredths, percentages scaled by 10,000 (46.5% = 465000), so no
 * floating-point arithmetic is used anywhere.
 *  - users.is_super_admin: set only with `php artisan admin:super-admin {id}` (never from the UI).
 *  - calc_partners: profit-sharing partners (separate from referral partners). Removal is a soft flag.
 *  - calc_partner_versions / _items: the partner list and percentages effective from a month (YYYY-MM).
 *  - calc_projects: independent projects; calc_months: one calculation per project and month.
 *    A finalized month keeps a frozen snapshot of its inputs, partners and results.
 *  - calc_audit: who changed what and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('is_super_admin')->default(false);
        });

        Schema::create('calc_partners', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->timestamp('removed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('calc_partner_versions', function (Blueprint $t) {
            $t->id();
            $t->string('effective_from', 7)->unique();     // YYYY-MM
            $t->string('note', 300)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('calc_partner_version_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('version_id')->constrained('calc_partner_versions')->cascadeOnDelete();
            $t->foreignId('partner_id')->constrained('calc_partners')->restrictOnDelete();
            $t->string('name', 80);                         // name as at this version
            $t->unsignedInteger('pct');                     // ×10,000
            $t->unsignedSmallInteger('position')->default(0);
        });

        Schema::create('calc_projects', function (Blueprint $t) {
            $t->id();
            $t->string('name', 150);
            $t->string('reference', 60)->nullable();
            $t->string('start_month', 7);
            $t->string('notes', 1000)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('calc_months', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained('calc_projects')->restrictOnDelete();
            $t->string('month', 7);                         // YYYY-MM
            $t->unsignedBigInteger('sft_centi')->nullable();        // SFT × 100
            $t->unsignedBigInteger('rate_paise')->nullable();       // per SFT
            $t->unsignedBigInteger('sold_paise')->nullable();       // only used when sold_manual
            $t->boolean('sold_manual')->default(false);
            $t->unsignedBigInteger('received_paise')->nullable();
            $t->unsignedBigInteger('unrecovered_paise')->nullable(); // profit base
            $t->unsignedInteger('profit_pct')->nullable();          // only used when profit_manual
            $t->boolean('profit_manual')->default(false);
            $t->unsignedInteger('deduction_pct')->default(300000);
            $t->json('partner_override')->nullable();       // [{partner_id, name, pct}] for this month only
            $t->string('notes', 1000)->nullable();
            $t->string('status', 10)->default('draft');     // draft | final
            $t->json('snapshot')->nullable();               // frozen inputs + partners + results when final
            $t->timestamp('finalized_at')->nullable();
            $t->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['project_id', 'month']);
        });

        Schema::create('calc_audit', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->nullable()->constrained('calc_projects')->restrictOnDelete();
            $t->foreignId('month_id')->nullable()->constrained('calc_months')->restrictOnDelete();
            $t->string('action', 30);
            $t->string('summary', 500)->nullable();
            $t->json('changes')->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('user_name', 120)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['project_id', 'id']);
            $t->index(['month_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calc_audit');
        Schema::dropIfExists('calc_months');
        Schema::dropIfExists('calc_projects');
        Schema::dropIfExists('calc_partner_version_items');
        Schema::dropIfExists('calc_partner_versions');
        Schema::dropIfExists('calc_partners');
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('is_super_admin');
        });
    }
};
