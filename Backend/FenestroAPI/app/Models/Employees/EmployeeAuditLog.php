<?php

namespace App\Models\Employees;

use Illuminate\Database\Eloquent\Model;

/** Who changed what on an employee record (append-only; sensitive values are never stored here). */
class EmployeeAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['employee_id', 'event', 'changes', 'summary', 'user_id', 'user_name'];

    protected $casts = ['changes' => 'array', 'created_at' => 'datetime'];
}
