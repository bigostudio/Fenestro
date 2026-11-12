<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Commission paid TO a referral partner for one referral (never a customer receipt). Recorded by an
 * administrator; only status "paid" counts. A wrong entry is voided (kept, with the reason), never deleted.
 */
class PartnerCommissionPayment extends Model
{
    public const PAID = 'paid';

    public const VOID = 'void';

    protected $fillable = ['partner_id', 'lead_id', 'lead_no', 'customer_name', 'amount', 'paid_on', 'reference', 'notes', 'status', 'void_reason', 'voided_by', 'voided_at', 'recorded_by'];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_on' => 'date:Y-m-d',
        'voided_at' => 'datetime',
    ];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'partner_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
