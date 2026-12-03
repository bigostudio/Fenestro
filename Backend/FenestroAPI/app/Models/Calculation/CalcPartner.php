<?php

namespace App\Models\Calculation;

use Illuminate\Database\Eloquent\Model;

/** A profit-sharing partner (Calculation module; separate from referral partners). */
class CalcPartner extends Model
{
    protected $table = 'calc_partners';

    protected $fillable = ['name', 'removed_at'];

    protected function casts(): array
    {
        return ['removed_at' => 'datetime'];
    }
}
