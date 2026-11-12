<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A reusable offer in the admin's offer catalogue (Admin → Partners → Offer Catalogue). */
class PartnerOffer extends Model
{
    protected $fillable = ['name', 'description', 'commission_rate', 'starts_on', 'ends_on', 'is_active', 'promo_message', 'eligibility', 'created_by', 'updated_by'];

    protected $casts = [
        'commission_rate' => 'decimal:2',
        'starts_on' => 'date:Y-m-d',
        'ends_on' => 'date:Y-m-d',
        'is_active' => 'boolean',
    ];

    public function assignments(): HasMany
    {
        return $this->hasMany(PartnerOfferAssignment::class, 'offer_id');
    }
}
