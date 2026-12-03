<?php

namespace App\Models\Employees;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One entry in an employee's advance ledger: an advance given (type 'paid') or money paid back (type 'repaid').
 * Outstanding = Advance Paid − Advance Paid Back. Removing an entry soft-deletes it (kept, audited); the ledger
 * never touches attendance or salary.
 */
class EmployeeAdvance extends Model
{
    use SoftDeletes;

    public const PAID = 'paid';

    public const REPAID = 'repaid';

    public const TYPES = [self::PAID, self::REPAID];

    public const LABELS = [self::PAID => 'Advance Paid', self::REPAID => 'Advance Paid Back'];

    protected $attributes = ['type' => self::PAID];

    protected $fillable = ['employee_id', 'date', 'type', 'amount', 'reason', 'payment_mode', 'remarks', 'created_by', 'updated_by', 'deleted_by'];

    protected $casts = ['date' => 'date:Y-m-d', 'amount' => 'decimal:2'];
}
