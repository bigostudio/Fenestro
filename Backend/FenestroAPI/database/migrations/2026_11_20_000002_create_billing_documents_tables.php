<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice & Quotation (2026-11-20). Separate from customer orders: an invoice / quotation keeps its own snapshot of the
 * buyer as printed on it (a tax document must not change when a customer record changes later).
 *  - billing_documents: one invoice or quotation. `data` holds the printed fields (parties, lines, tax rates,
 *    transport); `totals` are recalculated by the server on every save. `extraction` keeps how the fields were read
 *    from the uploaded e-Way Bill (text / OCR), the e-Way Bill's own totals and the flags an admin must resolve.
 *  - billing_document_events: history (uploaded, saved, generated, regenerated, removed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_documents', function (Blueprint $t) {
            $t->id();
            $t->string('doc_type', 12);                     // invoice | quotation
            $t->string('number', 30)->nullable();           // e.g. INV-101 (may be missing on a draft)
            $t->date('doc_date')->nullable();
            $t->string('customer_name', 150)->nullable();   // listing / search (the full snapshot is in data)
            $t->string('customer_gstin', 15)->nullable();
            $t->string('eway_bill_no', 12)->nullable();
            $t->decimal('total', 14, 2)->default(0);
            $t->string('status', 10)->default('draft');     // draft | final (generated at least once)
            $t->json('data');
            $t->json('totals');
            $t->json('extraction')->nullable();
            $t->string('source_path')->nullable();          // uploaded e-Way Bill PDF (private disk)
            $t->string('source_name', 200)->nullable();
            $t->string('source_sha256', 64)->nullable();
            $t->unsignedInteger('generated_count')->default(0);
            $t->timestamp('last_generated_at')->nullable();
            $t->string('last_generated_hash', 64)->nullable(); // data hash at the last generation (changed since?)
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['doc_type', 'number']);
            $t->index('source_sha256');
            $t->index('eway_bill_no');
        });

        Schema::create('billing_document_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('billing_document_id')->constrained('billing_documents')->restrictOnDelete();
            $t->string('event', 30);
            $t->string('summary', 500)->nullable();
            $t->json('changes')->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('user_name', 120)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['billing_document_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_document_events');
        Schema::dropIfExists('billing_documents');
    }
};
