<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An offer given to one partner, with that partner's customised terms (a snapshot of the catalogue offer at
 * assignment time). Never edited or deleted afterwards: a new assignment supersedes the previous one, so the
 * history of what each partner was offered is kept.
 */
class PartnerOfferAssignment extends Model
{
    public const ACTIVE = 'active';

    public const SUPERSEDED = 'superseded';

    public const ENDED = 'ended';

    protected $fillable = ['partner_id', 'offer_id', 'offer_name', 'description', 'commission_rate', 'starts_on', 'ends_on', 'promo_message', 'eligibility', 'status', 'assigned_by', 'assigned_at', 'ended_at'];

    protected $casts = [
        'commission_rate' => 'decimal:2',
        'starts_on' => 'date:Y-m-d',
        'ends_on' => 'date:Y-m-d',
        'assigned_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'partner_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(PartnerOffer::class, 'offer_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
