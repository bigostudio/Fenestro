<?php

namespace App\Support;

use App\Models\Employees\Employee;
use App\Models\Employees\EmployeeAdvance;
use App\Models\Employees\EmployeeAuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Employee records (Insights → Employee Records & Payroll): IDs, masking, the API shape and the audit log.
 * Aadhaar / PAN never leave the server except through the explicit, audited "show full" request of an admin
 * allowed by config employees.sensitive_admins.
 */
final class EmployeeRecords
{
    /** Fields whose changes are audited with old → new values. */
    private const AUDITED = ['name', 'address', 'phone', 'date_of_birth', 'date_of_joining', 'date_of_exit', 'role', 'monthly_salary',
        'blood_group', 'father_name', 'family_contact', 'alternate_contact'];

    /** Next PV-EID-NNN. The counter row is written first (row / write lock), so two saves never get the same ID. */
    public static function nextCode(): string
    {
        $prefix = (string) config('employees.id_prefix', 'PV-EID');
        $t = DB::table('employee_id_counters');
        $t->clone()->insertOrIgnore(['prefix' => $prefix, 'last_serial' => 0, 'created_at' => now(), 'updated_at' => now()]);
        do {
            $t->clone()->where('prefix', $prefix)->increment('last_serial', 1, ['updated_at' => now()]);
            $code = sprintf('%s-%03d', $prefix, (int) $t->clone()->where('prefix', $prefix)->value('last_serial'));
        } while (Employee::withTrashed()->where('employee_code', $code)->exists());

        return $code;
    }

    public static function maskAadhaar(?string $last4): ?string
    {
        return $last4 ? 'XXXX XXXX '.$last4 : null;
    }

    public static function maskPan(?string $last4): ?string
    {
        return $last4 ? 'XXXXXX'.$last4 : null;
    }

    /** Admins allowed to see / change full Aadhaar and PAN (config employees.sensitive_admins; empty = every admin). */
    public static function canSeeSensitive(?User $user): bool
    {
        if (! $user || ! $user->isAdmin()) {
            return false;
        }
        $allowed = array_map('mb_strtolower', (array) config('employees.sensitive_admins', []));

        return ! $allowed || in_array(mb_strtolower((string) $user->email), $allowed, true);
    }

    /** API shape: masked identity numbers, salary rates for the current month, employment history. */
    public static function present(Employee $e, ?CarbonImmutable $for = null): array
    {
        $for ??= CarbonImmutable::now(Payroll::timezone());
        $w = Payroll::workingDays($for->year, $for->month);
        $monthly = round((float) $e->monthly_salary, 2);
        $advances = EmployeeAdvance::where('employee_id', $e->id);

        return [
            'id' => $e->id,
            'employee_code' => $e->employee_code,
            'name' => $e->name,
            'has_photo' => (bool) $e->photo_path,
            'photo_version' => $e->photo_path ? substr(md5($e->photo_path), 0, 8) : null,
            'address' => $e->address,
            'phone' => $e->phone,
            'date_of_birth' => $e->date_of_birth?->format('Y-m-d'),
            'aadhaar_masked' => self::maskAadhaar($e->aadhaar_last4),
            'pan_masked' => self::maskPan($e->pan_last4),
            'date_of_joining' => $e->date_of_joining?->format('Y-m-d'),
            'date_of_exit' => $e->date_of_exit?->format('Y-m-d'),
            'role' => $e->role,
            'monthly_salary' => $monthly,
            // Rates for the current month (W = its working days); the attendance view gives them per month.
            'rates' => [
                'month' => $for->format('F Y'), 'working_days' => $w,
                'salary_per_day' => $w ? round($monthly / $w, 2) : 0.0,
                'salary_per_half_day' => $w ? round($monthly / $w / 2, 2) : 0.0,
            ],
            'blood_group' => $e->blood_group,
            'father_name' => $e->father_name,
            'family_contact' => $e->family_contact,
            'alternate_contact' => $e->alternate_contact,
            'deleted' => $e->trashed(),
            'deleted_at' => $e->deleted_at?->toIso8601String(),
            'exit_remarks' => $e->exit_remarks,
            'rehire_status' => $e->rehire_status,
            'rehire_note' => $e->rehire_note,
            // Advance ledger totals (shown in the Advance tab; never part of salary).
            'advance_total' => round((float) $advances->where('type', '!=', 'repaid')->sum('amount'), 2),
            'previous_periods' => $e->periods()->get()->map(fn ($p) => [
                'joined_on' => $p->joined_on->format('Y-m-d'), 'exited_on' => $p->exited_on->format('Y-m-d'),
                'role' => $p->role, 'monthly_salary' => $p->monthly_salary !== null ? (float) $p->monthly_salary : null,
                'exit_remarks' => $p->exit_remarks, 'rehire_note' => $p->rehire_note,
            ])->all(),
        ];
    }

    /** Old → new values of the audited fields that changed (dates and money normalised). */
    public static function diff(array $before, Employee $e): array
    {
        $out = [];
        foreach (self::AUDITED as $f) {
            $old = $before[$f] ?? null;
            $new = $e->getAttribute($f);
            $norm = fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : ($f === 'monthly_salary' && $v !== null ? number_format((float) $v, 2, '.', '') : $v);
            if ($norm($old) !== $norm($new)) {
                $out[$f] = ['old' => $norm($old), 'new' => $norm($new)];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> the audited fields as they are now */
    public static function snapshot(Employee $e): array
    {
        return collect(self::AUDITED)->mapWithKeys(fn ($f) => [$f => $e->getAttribute($f)])->all();
    }

    public static function audit(Employee $e, string $event, ?User $user, array $changes = [], ?string $summary = null): void
    {
        EmployeeAuditLog::create([
            'employee_id' => $e->id, 'event' => $event, 'changes' => $changes ?: null, 'summary' => $summary !== null ? mb_substr($summary, 0, 500) : null,
            'user_id' => $user?->id, 'user_name' => $user?->name,
        ]);
    }
}
