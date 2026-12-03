<?php

namespace App\Models\Calculation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One project's calculation for one month. A finalized month is read from its frozen snapshot. */
class CalcMonth extends Model
{
    protected $table = 'calc_months';

    protected $fillable = [
        'project_id', 'month', 'sft_centi', 'rate_paise', 'sold_paise', 'sold_manual', 'received_paise',
        'unrecovered_paise', 'profit_pct', 'profit_manual', 'deduction_pct', 'partner_override', 'notes',
        'status', 'snapshot', 'finalized_at', 'finalized_by', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'sft_centi' => 'integer', 'rate_paise' => 'integer', 'sold_paise' => 'integer', 'sold_manual' => 'boolean',
            'received_paise' => 'integer', 'unrecovered_paise' => 'integer', 'profit_pct' => 'integer',
            'profit_manual' => 'boolean', 'deduction_pct' => 'integer', 'partner_override' => 'array',
            'snapshot' => 'array', 'finalized_at' => 'datetime', 'project_id' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(CalcProject::class, 'project_id');
    }

    public function isFinal(): bool
    {
        return $this->status === 'final';
    }
}
