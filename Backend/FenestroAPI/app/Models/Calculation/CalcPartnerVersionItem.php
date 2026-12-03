<?php

namespace App\Models\Calculation;

use Illuminate\Database\Eloquent\Model;

class CalcPartnerVersionItem extends Model
{
    protected $table = 'calc_partner_version_items';

    public $timestamps = false;

    protected $fillable = ['version_id', 'partner_id', 'name', 'pct', 'position'];

    protected function casts(): array
    {
        return ['pct' => 'integer', 'partner_id' => 'integer'];
    }
}
