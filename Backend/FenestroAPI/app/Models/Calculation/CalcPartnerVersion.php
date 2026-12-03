<?php

namespace App\Models\Calculation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The partner list and percentages effective from a month (YYYY-MM) until the next version. */
class CalcPartnerVersion extends Model
{
    protected $table = 'calc_partner_versions';

    protected $fillable = ['effective_from', 'note', 'created_by'];

    public function items(): HasMany
    {
        return $this->hasMany(CalcPartnerVersionItem::class, 'version_id')->orderBy('position')->orderBy('id');
    }
}
