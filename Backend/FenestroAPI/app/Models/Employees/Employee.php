<?php

namespace App\Models\Employees;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An employee (Insights → Employee Records & Payroll). Soft deletes: Delete Employee moves the person to
 * "Deleted Employees" — the record, attendance, advances and history are never erased; Restore / Rehire
 * brings back the same row with the same employee_code.
 *
 * Aadhaar and PAN use the encrypted cast (stored encrypted with APP_KEY); aadhaar_last4 / pan_last4 hold only
 * the last four characters for the masked display. They are $hidden so they never leave the server by accident.
 */
class Employee extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'employee_code', 'name', 'photo_path', 'address', 'phone', 'date_of_birth', 'aadhaar', 'aadhaar_last4', 'pan', 'pan_last4',
        'date_of_joining', 'date_of_exit', 'role', 'monthly_salary', 'blood_group', 'father_name', 'family_contact', 'alternate_contact',
        'exit_remarks', 'rehire_status', 'rehire_note', 'created_by', 'updated_by', 'deleted_by',
    ];

    protected $hidden = ['aadhaar', 'pan', 'photo_path'];

    protected $casts = [
        'aadhaar' => 'encrypted',
        'pan' => 'encrypted',
        'date_of_birth' => 'date:Y-m-d',
        'date_of_joining' => 'date:Y-m-d',
        'date_of_exit' => 'date:Y-m-d',
        'monthly_salary' => 'decimal:2',
    ];

    public function attendance(): HasMany
    {
        return $this->hasMany(EmployeeAttendance::class);
    }

    public function advances(): HasMany
    {
        return $this->hasMany(EmployeeAdvance::class);
    }

    public function periods(): HasMany
    {
        return $this->hasMany(EmploymentPeriod::class)->orderBy('joined_on');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(EmployeeAuditLog::class)->orderByDesc('id');
    }
}
