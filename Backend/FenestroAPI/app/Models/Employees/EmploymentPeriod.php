<?php

namespace App\Models\Employees;

use Illuminate\Database\Eloquent\Model;

/** An earlier, finished employment period of a rehired employee (the current period is on the employee). */
class EmploymentPeriod extends Model
{
    protected $table = 'employee_employment_periods';

    protected $fillable = ['employee_id', 'joined_on', 'exited_on', 'role', 'monthly_salary', 'exit_remarks', 'rehire_note'];

    protected $casts = ['joined_on' => 'date:Y-m-d', 'exited_on' => 'date:Y-m-d', 'monthly_salary' => 'decimal:2'];
}
