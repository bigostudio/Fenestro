<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;

/** One entry in an invoice / quotation's history (never edited). */
class BillingDocumentEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['billing_document_id', 'event', 'summary', 'changes', 'user_id', 'user_name'];

    protected $casts = ['changes' => 'array', 'created_at' => 'datetime'];
}
