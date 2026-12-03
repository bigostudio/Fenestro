<?php

namespace App\Models\Employees;

use Illuminate\Database\Eloquent\Model;

/** One employee's attendance on one date (unique per employee and date). */
class EmployeeAttendance extends Model
{
    protected $table = 'employee_attendance';

    public const FULL_PRESENT = 'full_present';

    public const HALF_PRESENT = 'half_present';

    public const FULL_ABSENT = 'full_absent';

    public const HALF_ABSENT = 'half_absent';

    /** Worked on a Sunday or declared holiday (an exception for this employee only, 2026-11-20). */
    public const WORKED_FULL = 'worked_full';

    public const WORKED_HALF = 'worked_half';

    /** Every value a saved record can hold (earlier records may be Full / Half Day Present). */
    public const STATUSES = [self::FULL_PRESENT, self::HALF_PRESENT, self::FULL_ABSENT, self::HALF_ABSENT, self::WORKED_FULL, self::WORKED_HALF];

    /**
     * What an admin records since 2026-11-19: only absences. A working day with no record counts as Full Day
     * Present (App\Support\Payroll), so presence is never marked by hand.
     */
    public const ENTRY_STATUSES = [self::FULL_ABSENT, self::HALF_ABSENT];

    /**
     * What an admin can record on a Sunday or declared holiday: the day stays a holiday unless the employee worked.
     * Worked days are paid on top (1 or ½ day's salary); they are never absences and never change the working days.
     */
    public const HOLIDAY_WORK_STATUSES = [self::WORKED_FULL, self::WORKED_HALF];

    public const LABELS = [
        self::FULL_PRESENT => 'Full Day Present', self::HALF_PRESENT => 'Half Day Present',
        self::FULL_ABSENT => 'Full Day Absent', self::HALF_ABSENT => 'Half Day Absent',
        self::WORKED_FULL => 'Worked Full Day', self::WORKED_HALF => 'Worked Half Day',
    ];

    protected $fillable = ['employee_id', 'date', 'status', 'updated_by'];

    protected $casts = ['date' => 'date:Y-m-d'];
}
