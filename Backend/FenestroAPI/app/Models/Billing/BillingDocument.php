<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** An invoice or quotation (Invoice & Quotation module). Removing one soft-deletes it; its history is kept. */
class BillingDocument extends Model
{
    use SoftDeletes;

    public const INVOICE = 'invoice';

    public const QUOTATION = 'quotation';

    public const TYPES = [self::INVOICE, self::QUOTATION];

    protected $fillable = [
        'doc_type', 'number', 'doc_date', 'customer_name', 'customer_gstin', 'eway_bill_no', 'total', 'status', 'data', 'totals',
        'extraction', 'source_path', 'source_name', 'source_sha256', 'created_by', 'updated_by',
    ];

    protected $hidden = ['source_path'];

    protected $casts = [
        'doc_date' => 'date:Y-m-d', 'total' => 'decimal:2', 'data' => 'array', 'totals' => 'array', 'extraction' => 'array',
        'last_generated_at' => 'datetime', 'generated_count' => 'integer',
    ];

    public function events(): HasMany
    {
        return $this->hasMany(BillingDocumentEvent::class)->orderByDesc('id');
    }
}
