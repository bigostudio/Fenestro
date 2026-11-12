<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partner referral commission (approved business rules, 2026-11-09):
 *  - partner_offers: reusable offer catalogue (admin-managed).
 *  - partner_offer_assignments: offer given to one partner, with that partner's customised terms. History is
 *    never overwritten: a new assignment supersedes the previous one.
 *  - leads.commission_rate: the ₹/SFT rate that applies to THIS referral (a snapshot; defaults from the partner's
 *    active offer when the lead is created; later offers never change it). leads.eligible_sft_override: admin
 *    override of the linked project's SFT.
 *  - om_orders.lead_id: links a Customer & Orders project to the referral it came from (one project per referral).
 *  - partner_commission_payments: money paid TO partners (separate from customer receipts).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_offers', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120)->unique();
            $t->text('description')->nullable();
            $t->decimal('commission_rate', 10, 2);
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->boolean('is_active')->default(true);
            $t->string('promo_message', 500)->nullable();
            $t->text('eligibility')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('partner_offer_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('partner_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('offer_id')->nullable()->constrained('partner_offers')->nullOnDelete();
            $t->string('offer_name', 120);
            $t->text('description')->nullable();
            $t->decimal('commission_rate', 10, 2);
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->string('promo_message', 500)->nullable();
            $t->text('eligibility')->nullable();
            $t->string('status', 20)->default('active'); // active | superseded | ended
            $t->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('assigned_at');
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->index(['partner_id', 'status']);
        });

        Schema::table('leads', function (Blueprint $t) {
            $t->decimal('commission_rate', 10, 2)->nullable();
            $t->decimal('eligible_sft_override', 12, 2)->nullable();
            $t->foreignId('offer_assignment_id')->nullable()->constrained('partner_offer_assignments')->nullOnDelete();
        });

        Schema::table('om_orders', function (Blueprint $t) {
            $t->foreignId('lead_id')->nullable()->unique()->constrained('leads')->nullOnDelete();
        });

        Schema::create('partner_commission_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('partner_id')->constrained('users')->restrictOnDelete(); // financial history is never deleted with a partner
            $t->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $t->string('lead_no', 40)->nullable();      // snapshot, kept if the lead is ever deleted
            $t->string('customer_name')->nullable();    // snapshot
            $t->decimal('amount', 12, 2);
            $t->date('paid_on');
            $t->string('reference', 100);
            $t->text('notes')->nullable();
            $t->string('status', 20)->default('paid');  // paid | void (only paid counts)
            $t->string('void_reason', 500)->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['partner_id', 'reference']);     // no duplicate payment entries
            $t->index(['lead_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_commission_payments');
        Schema::table('om_orders', function (Blueprint $t) {
            $t->dropForeign(['lead_id']);
            $t->dropUnique(['lead_id']);
            $t->dropColumn('lead_id');
        });
        Schema::table('leads', function (Blueprint $t) {
            $t->dropForeign(['offer_assignment_id']);
            $t->dropColumn(['commission_rate', 'eligible_sft_override', 'offer_assignment_id']);
        });
        Schema::dropIfExists('partner_offer_assignments');
        Schema::dropIfExists('partner_offers');
    }
};
