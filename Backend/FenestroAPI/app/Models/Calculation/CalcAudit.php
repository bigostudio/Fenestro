<?php

namespace App\Models\Calculation;

use Illuminate\Database\Eloquent\Model;

/** Who changed what in the Calculation module, and when. Never edited or deleted. */
class CalcAudit extends Model
{
    protected $table = 'calc_audit';

    public const UPDATED_AT = null;

    protected $fillable = ['project_id', 'month_id', 'action', 'summary', 'changes', 'user_id', 'user_name', 'user_email'];

    protected function casts(): array
    {
        return ['changes' => 'array'];
    }
}
