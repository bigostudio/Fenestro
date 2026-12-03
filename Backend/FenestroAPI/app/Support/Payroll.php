<?php

namespace App\Support;

use App\Models\ActionHub\Holiday;
use App\Models\Employees\Employee;
use App\Models\Employees\EmployeeAttendance;
use Carbon\CarbonImmutable;

/**
 * Payroll rules — the ONE place they live (Insights → Employee Records & Payroll, 2026-11-19). The page and the
 * PDF show what this returns, so the screen, the report and the server always agree.
 *
 *  Working days (W)  = days of the calendar month that are not a Sunday (config employees.weekly_off) and not a
 *                      declared holiday (Holiday Calendar = the company holiday list, table action_hub_holidays).
 *  Salary per day    = Monthly salary / W.            Salary per half day = Salary per day / 2.
 *  Default           = a working day in the employment period with NO record is Full Day Present (2026-11-19):
 *                      admins record only absences (Full Day Absent / Half Day Absent).
 *  Day value         = Full Day Present (or no record) 1 · Half Day Absent ½ (the other half was worked)
 *                      · Full Day Absent 0. Earlier "Half Day Present" records are kept and count ½.
 *                      Sundays and declared holidays are not working days: never paid as a working day and never
 *                      deducted. Days before joining / after exit are not employment days.
 *  Holiday work      = (2026-11-20) a Sunday / declared holiday stays a holiday unless the admin records that THIS
 *                      employee worked: Worked Full Day adds 1 day's salary, Worked Half Day ½ (at Salary per day,
 *                      so W is unchanged). One record per employee and date, and each kind of record only counts on
 *                      its kind of day (absences on working days, worked on Sundays / holidays): a record left over
 *                      after a holiday is declared or removed is ignored, so no day is ever paid twice.
 *  Future dates      = working days after today are not counted at all yet (not worked, not payable, not deducted).
 *                      Absences may be recorded on them in advance; they count once the date arrives.
 *  Payable salary    = Monthly salary × (earned day units incl. holiday work) / W — so attending every working day pays exactly the
 *                      monthly salary (once the month is over), and a mid-month joiner is paid only for the days worked.
 *  Deductions        = Monthly salary × (Full Day Absent + ½ × (Half Day Absent + earlier Half Day Present)) / W.
 *
 * Advances are separate: they are listed with the payroll but never deducted from it automatically.
 */
final class Payroll
{
    public const SUNDAY = 'sunday';

    public const HOLIDAY = 'holiday';

    public const NOT_EMPLOYED = 'not_employed';

    public const WORKING = 'working';

    /** Value of one day, in working-day units. */
    public const UNITS = [
        EmployeeAttendance::FULL_PRESENT => 1.0, EmployeeAttendance::HALF_PRESENT => 0.5,
        EmployeeAttendance::HALF_ABSENT => 0.5, EmployeeAttendance::FULL_ABSENT => 0.0,
        EmployeeAttendance::WORKED_FULL => 1.0, EmployeeAttendance::WORKED_HALF => 0.5, // on a Sunday / holiday
    ];

    public static function timezone(): string
    {
        return (string) config('action_hub.timezone', 'Asia/Kolkata');
    }

    /** @return array<string, array{name: string, description: ?string}> date => holiday, for the month */
    public static function holidays(int $year, int $month): array
    {
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0, self::timezone());

        return Holiday::whereBetween('date', [$start->toDateString(), $start->endOfMonth()->toDateString()])->orderBy('date')->get()
            ->mapWithKeys(fn (Holiday $h) => [$h->date->format('Y-m-d') => ['name' => $h->name, 'description' => $h->description]])->all();
    }

    public static function isWeeklyOff(CarbonImmutable $day): bool
    {
        return in_array($day->dayOfWeek, array_map('intval', (array) config('employees.weekly_off', [0])), true);
    }

    /** Company working days in the month (W): not a Sunday, not a declared holiday. */
    public static function workingDays(int $year, int $month, ?array $holidays = null): int
    {
        $holidays ??= self::holidays($year, $month);
        $day = CarbonImmutable::create($year, $month, 1, 0, 0, 0, self::timezone());
        $n = 0;
        $length = $day->daysInMonth; // fixed before the loop: $day moves on each day
        for ($i = 1; $i <= $length; $i++, $day = $day->addDay()) {
            if (! self::isWeeklyOff($day) && ! isset($holidays[$day->toDateString()])) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Employment periods [[from, to|null]] as Y-m-d strings: earlier periods of a rehired employee plus the
     * current one (to = date of exit, or null while employed).
     *
     * @return list<array{0: string, 1: ?string}>
     */
    public static function periods(Employee $e): array
    {
        $out = $e->periods()->get()->map(fn ($p) => [$p->joined_on->format('Y-m-d'), $p->exited_on->format('Y-m-d')])->all();
        $out[] = [$e->date_of_joining->format('Y-m-d'), $e->date_of_exit?->format('Y-m-d')];

        return $out;
    }

    public static function employedOn(array $periods, string $date): bool
    {
        foreach ($periods as [$from, $to]) {
            if ($date >= $from && ($to === null || $date <= $to)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The attendance calendar and payroll of one employee for one month.
     *
     * @return array{year: int, month: int, label: string, days: list<array>, summary: array}
     */
    public static function month(Employee $e, int $year, int $month): array
    {
        $tz = self::timezone();
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0, $tz);
        $holidays = self::holidays($year, $month);
        $periods = self::periods($e);
        $marks = EmployeeAttendance::where('employee_id', $e->id)
            ->whereBetween('date', [$start->toDateString(), $start->endOfMonth()->toDateString()])->get()
            ->mapWithKeys(fn (EmployeeAttendance $a) => [$a->date->format('Y-m-d') => $a->status])->all();

        // Future dates (2026-11-19): a day after today (company timezone) has not happened yet. It is never counted as
        // worked, payable or deducted; an absence recorded in advance is only "planned" until that date arrives.
        $today = CarbonImmutable::now($tz)->toDateString();
        $count = array_fill_keys(EmployeeAttendance::STATUSES, 0);
        $planned = array_fill_keys(EmployeeAttendance::STATUSES, 0);
        $sundays = $declared = $eligible = $unmarked = $notEmployedWorking = $upcoming = $ignored = 0;
        $days = [];
        for ($i = 1, $day = $start; $i <= $start->daysInMonth; $i++, $day = $day->addDay()) {
            $date = $day->toDateString();
            $future = $date > $today;
            $employed = self::employedOn($periods, $date);
            $kind = ! $employed ? self::NOT_EMPLOYED : (self::isWeeklyOff($day) ? self::SUNDAY : (isset($holidays[$date]) ? self::HOLIDAY : self::WORKING));
            $raw = $marks[$date] ?? null;
            $off = $kind === self::SUNDAY || $kind === self::HOLIDAY;
            $worked = in_array($raw, EmployeeAttendance::HOLIDAY_WORK_STATUSES, true);
            // A record counts only on its kind of day: absences (and earlier present records) on working days,
            // Worked Full / Half on Sundays and holidays. Anything else (left over after the holiday calendar
            // changed) is ignored — never paid twice, never deducted on a holiday.
            $status = ($kind === self::WORKING && $raw && ! $worked) || ($off && $worked) ? $raw : null;
            if ($raw && $status === null && $kind !== self::NOT_EMPLOYED) {
                $ignored++;
            }
            if ($off) {
                $kind === self::SUNDAY ? $sundays++ : $declared++;
                if ($status) {
                    $future ? $planned[$status]++ : $count[$status]++;
                }
            } elseif ($kind === self::WORKING) {
                $eligible++;
                if ($future) {
                    $upcoming++;
                    $status && $planned[$status]++;
                } else {
                    // No record = Full Day Present (the default since 2026-11-19) — today and earlier days only.
                    $status ? $count[$status]++ : $unmarked++;
                }
            } elseif (! self::isWeeklyOff($day) && ! isset($holidays[$date])) {
                $notEmployedWorking++;
            }
            $days[] = [
                'date' => $date, 'day' => $i, 'weekday' => $day->format('D'), 'weekday_index' => $day->dayOfWeek,
                'kind' => $kind, 'status' => $status,
                // Working days take an absence; Sundays / holidays (while employed) take Worked Full / Half Day.
                'editable' => $kind !== self::NOT_EMPLOYED,
                'entry' => $kind === self::WORKING ? 'absence' : ($off ? 'holiday_work' : null),
                'future' => $future,
                // A working day (today or earlier) with no record is counted as Full Day Present.
                'default_present' => $kind === self::WORKING && $status === null && ! $future,
                'holiday' => $holidays[$date]['name'] ?? null,
                // A Sunday / holiday before joining or after exit is shown, but never counts for this employee.
                'is_sunday' => self::isWeeklyOff($day), 'is_holiday' => isset($holidays[$date]),
            ];
        }

        $w = self::workingDays($year, $month, $holidays);
        $monthly = round((float) $e->monthly_salary, 2);
        $fullPresent = $count[EmployeeAttendance::FULL_PRESENT] + $unmarked; // a day with no record is Full Day Present
        $units = $fullPresent + 0.5 * ($count[EmployeeAttendance::HALF_PRESENT] + $count[EmployeeAttendance::HALF_ABSENT]);
        // Sundays / holidays worked: paid on top at the day rate (W is not changed).
        $holidayUnits = $count[EmployeeAttendance::WORKED_FULL] + 0.5 * $count[EmployeeAttendance::WORKED_HALF];
        $absentUnits = $count[EmployeeAttendance::FULL_ABSENT] + 0.5 * ($count[EmployeeAttendance::HALF_PRESENT] + $count[EmployeeAttendance::HALF_ABSENT]);
        $perDay = $w > 0 ? $monthly / $w : 0.0;

        return [
            'year' => $year, 'month' => $month, 'label' => $start->format('F Y'),
            'days' => $days,
            'summary' => [
                'monthly_salary' => $monthly,
                'working_days' => $w,                          // company working days in the month (W)
                'salary_per_day' => round($perDay, 2),
                'salary_per_half_day' => round($perDay / 2, 2),
                'worked_full_days' => $fullPresent,            // includes the days with no record (default present)
                // A Half Day Absent is half a day worked; earlier Half Day Present records count the same.
                'worked_half_days' => $count[EmployeeAttendance::HALF_PRESENT] + $count[EmployeeAttendance::HALF_ABSENT],
                'absent_full_days' => $count[EmployeeAttendance::FULL_ABSENT],
                'absent_half_days' => $count[EmployeeAttendance::HALF_ABSENT],
                'present_by_default_days' => $unmarked,       // working days with no record, counted as Full Day Present
                'half_present_records' => $count[EmployeeAttendance::HALF_PRESENT], // earlier records, kept as they are
                'total_holidays' => $declared,                 // declared holidays while employed
                'total_sundays' => $sundays,                   // Sundays while employed
                'employment_working_days' => $eligible,        // working days while employed this month
                'not_employed_working_days' => $notEmployedWorking,
                'as_of' => $today,                              // payroll counts working days up to this date
                'upcoming_working_days' => $upcoming,          // working days after today: not counted yet
                'planned_absent_full_days' => $planned[EmployeeAttendance::FULL_ABSENT],  // recorded in advance
                'planned_absent_half_days' => $planned[EmployeeAttendance::HALF_ABSENT],
                'working_day_units' => $units,                 // paid units on working days
                'holiday_worked_full_days' => $count[EmployeeAttendance::WORKED_FULL],
                'holiday_worked_half_days' => $count[EmployeeAttendance::WORKED_HALF],
                'holiday_work_units' => $holidayUnits,
                'holiday_work_pay' => $w > 0 ? round($monthly * $holidayUnits / $w, 2) : 0.0,
                'planned_holiday_work_days' => $planned[EmployeeAttendance::WORKED_FULL] + $planned[EmployeeAttendance::WORKED_HALF],
                'ignored_records' => $ignored,                 // records on the wrong kind of day (not counted)
                'paid_day_units' => $units + $holidayUnits,    // all paid units: working days + holiday work
                'deductions' => $w > 0 ? round($monthly * $absentUnits / $w, 2) : 0.0,
                'payable_salary' => $w > 0 ? round($monthly * ($units + $holidayUnits) / $w, 2) : 0.0,
            ],
        ];
    }
}
