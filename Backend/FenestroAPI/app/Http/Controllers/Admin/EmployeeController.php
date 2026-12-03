<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActionHub\Holiday;
use App\Models\Employees\Employee;
use App\Models\Employees\EmployeeAdvance;
use App\Models\Employees\EmployeeAttendance;
use App\Models\Employees\EmploymentPeriod;
use App\Support\ActionHub;
use App\Support\EmployeeRecords;
use App\Support\Payroll;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Insights → Employee Records & Payroll (admin only: routes/api.php, admin middleware — every endpoint checks the
 * admin role on the server). Employees are soft-deleted (Deleted Employees) and restored with the same ID; payroll
 * records (attendance, advances, history) are never erased. Every change is written to employee_audit_logs.
 */
class EmployeeController extends Controller
{
    private const NO_HTML = 'not_regex:/[<>]/';

    private const PHONE = 'regex:/^[6-9]\d{9}$/';

    // ── Employees ─────────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['active', 'deleted'])]]);
        $q = ($data['status'] ?? 'active') === 'deleted' ? Employee::onlyTrashed()->orderByDesc('deleted_at') : Employee::query()->orderBy('employee_code');

        return response()->json(['data' => $q->get()->map(fn (Employee $e) => EmployeeRecords::present($e))->values(), 'config' => $this->config($request)]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => EmployeeRecords::present($this->find($id))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $employee = DB::transaction(function () use ($data, $request) {
            $e = new Employee($this->fields($data));
            $e->employee_code = EmployeeRecords::nextCode();
            $this->setSensitive($e, $data);
            $e->created_by = $e->updated_by = $request->user()->id;
            $e->save();
            EmployeeRecords::audit($e, 'created', $request->user(), array_merge(
                collect(EmployeeRecords::snapshot($e))->filter(fn ($v) => $v !== null && $v !== '')
                    ->map(fn ($v) => ['old' => null, 'new' => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v])->all(),
                $this->sensitiveChanges($data)), "Employee {$e->employee_code} added");

            return $e;
        });

        return response()->json(['message' => "{$employee->name} added as {$employee->employee_code}.", 'data' => EmployeeRecords::present($employee->fresh())], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $e = $this->findActive($id);
        $data = $this->validated($request, $e);
        DB::transaction(function () use ($e, $data, $request) {
            $before = EmployeeRecords::snapshot($e);
            $e->fill($this->fields($data));
            $this->setSensitive($e, $data);
            $this->guardAttendanceWindow($e);
            $e->updated_by = $request->user()->id;
            $e->save();
            $changes = EmployeeRecords::diff($before, $e) + $this->sensitiveChanges($data);
            if ($changes) {
                EmployeeRecords::audit($e, isset($changes['monthly_salary']) ? 'salary_changed' : 'updated', $request->user(), $changes,
                    'Changed: '.implode(', ', array_keys($changes)));
            }
        });

        return response()->json(['message' => 'Changes saved.', 'data' => EmployeeRecords::present($e->fresh())]);
    }

    /** Delete Employee: moves the employee to Deleted Employees (soft delete) with the date of exit. Nothing is erased. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $e = $this->findActive($id);
        $data = $request->validate([
            'date_of_exit' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$e->date_of_joining->format('Y-m-d'), 'before:2100-01-01'],
            'remarks' => ['nullable', 'string', 'max:500', self::NO_HTML],
        ], ['date_of_exit.after_or_equal' => 'The date of exit cannot be before the date of joining ('.$e->date_of_joining->format('d M Y').').']);
        DB::transaction(function () use ($e, $data, $request) {
            $before = EmployeeRecords::snapshot($e);
            $e->date_of_exit = $data['date_of_exit'];
            $this->guardAttendanceWindow($e);
            $e->forceFill(['exit_remarks' => $data['remarks'] ?? null, 'rehire_status' => null, 'rehire_note' => null,
                'deleted_by' => $request->user()->id, 'updated_by' => $request->user()->id])->save();
            $e->delete();
            EmployeeRecords::audit($e, 'deleted', $request->user(), EmployeeRecords::diff($before, $e),
                'Moved to Deleted Employees (exit '.CarbonImmutable::parse($data['date_of_exit'])->format('d M Y').')'.(($data['remarks'] ?? '') !== '' ? ': '.$data['remarks'] : ''));
        });

        return response()->json(['message' => "{$e->name} moved to Deleted Employees. Their records are kept and can be restored.", 'data' => EmployeeRecords::present($e->fresh())]);
    }

    /** Deleted Employees → Rehire Yes / No (No needs a note). Saved in the employee's history. */
    public function rehireDecision(Request $request, int $id): JsonResponse
    {
        $e = $this->findDeleted($id);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['yes', 'no'])],
            'note' => ['nullable', 'required_if:decision,no', 'string', 'max:1000', self::NO_HTML],
        ], ['note.required_if' => 'Enter a note explaining why this employee will not be rehired.']);
        $old = $e->rehire_status;
        $e->forceFill(['rehire_status' => $data['decision'], 'rehire_note' => $data['note'] ?? null, 'updated_by' => $request->user()->id])->save();
        EmployeeRecords::audit($e, 'rehire_decision', $request->user(), ['rehire_status' => ['old' => $old, 'new' => $data['decision']]],
            'Rehire: '.strtoupper($data['decision']).(($data['note'] ?? '') !== '' ? ' — '.$data['note'] : ''));

        return response()->json(['message' => $data['decision'] === 'yes' ? "{$e->name} can be rehired." : "Decision saved: {$e->name} will not be rehired.", 'data' => EmployeeRecords::present($e)]);
    }

    /**
     * Restore / Rehire (decision Yes): the same employee (same ID, details, attendance and advances) becomes active
     * again with a new date of joining; the finished period is kept in their employment history.
     */
    public function restore(Request $request, int $id): JsonResponse
    {
        $e = $this->findDeleted($id);
        if ($e->rehire_status !== 'yes') {
            return response()->json(['message' => 'Set Rehire to Yes before restoring this employee.'], 422);
        }
        $lastExit = $e->date_of_exit ?? $e->date_of_joining;
        $data = $request->validate([
            'date_of_joining' => ['required', 'date_format:Y-m-d', 'after:'.$lastExit->format('Y-m-d'), 'before:2100-01-01'],
        ], ['date_of_joining.after' => 'The new joining date must be after the last date of exit ('.$lastExit->format('d M Y').').']);
        DB::transaction(function () use ($e, $data, $request, $lastExit) {
            EmploymentPeriod::create([
                'employee_id' => $e->id, 'joined_on' => $e->date_of_joining, 'exited_on' => $lastExit, 'role' => $e->role,
                'monthly_salary' => $e->monthly_salary, 'exit_remarks' => $e->exit_remarks, 'rehire_note' => $e->rehire_note,
            ]);
            $e->restore();
            $e->forceFill(['date_of_joining' => $data['date_of_joining'], 'date_of_exit' => null, 'exit_remarks' => null, 'rehire_status' => null,
                'rehire_note' => null, 'deleted_by' => null, 'updated_by' => $request->user()->id])->save();
            EmployeeRecords::audit($e, 'rehired', $request->user(), ['date_of_joining' => ['old' => null, 'new' => $data['date_of_joining']]],
                'Rehired from '.CarbonImmutable::parse($data['date_of_joining'])->format('d M Y').' (previous period kept)');
        });

        return response()->json(['message' => "{$e->name} restored to Active Employees as {$e->employee_code}.", 'data' => EmployeeRecords::present($e->fresh())]);
    }

    // ── Photo and sensitive details ───────────────────────────────────────

    /**
     * Photo: PNG or JPG / JPEG (checked by extension, detected type, the file's own signature and size), stored on the
     * private disk with the extension of its real format — never publicly served.
     */
    public function uploadPhoto(Request $request, int $id): JsonResponse
    {
        $e = $this->findActive($id);
        $kb = self::photoMaxKb();
        $mb = round($kb / 1024, 1);
        $request->validate([
            'photo' => ['required', 'file', 'mimes:png,jpg,jpeg', 'mimetypes:image/png,image/jpeg,image/pjpeg', 'max:'.$kb, 'dimensions:min_width=40,min_height=40,max_width=8000,max_height=8000'],
        ], [
            'photo.required' => 'Choose a photo to upload.',
            // PHP refused the file before the app saw it (larger than the server's upload limit) or it arrived incomplete.
            'photo.uploaded' => "The photo did not reach the server complete: it is larger than the server allows ({$mb} MB) or the upload was interrupted.",
            'photo.mimes' => 'Upload a PNG or JPG image.', 'photo.mimetypes' => 'Upload a PNG or JPG image.',
            'photo.max' => "The photo must be at most {$mb} MB.",
            'photo.dimensions' => 'The photo must be a readable image between 40 and 8000 pixels on each side.',
        ]);
        $file = $request->file('photo');
        // The file's own signature decides the format (a renamed file is refused).
        $head = (string) file_get_contents($file->getRealPath(), false, null, 0, 8);
        $ext = $head === "\x89PNG\r\n\x1a\n" ? 'png' : (str_starts_with($head, "\xFF\xD8\xFF") ? 'jpg' : null);
        if (! $ext) {
            throw ValidationException::withMessages(['photo' => 'Upload a PNG or JPG image.']);
        }
        $disk = Storage::disk('local');
        $path = $file->storeAs((string) config('employees.photo_dir', 'employee-photos'), $e->employee_code.'-'.Str::random(16).'.'.$ext, 'local');
        if (! $path || ! $disk->exists($path)) {
            Log::error('Employee photo could not be stored', ['employee' => $e->id, 'disk_root' => 'storage/app/private']);

            return response()->json(['message' => 'The photo could not be stored on the server (the storage folder is not writable). Nothing was changed.'], 500);
        }
        $old = $e->photo_path;
        $e->forceFill(['photo_path' => $path, 'updated_by' => $request->user()->id])->save();
        if ($old && $old !== $path) {
            $disk->delete($old);
        }
        EmployeeRecords::audit($e, 'photo_updated', $request->user(), [], $old ? 'Photo replaced' : 'Photo added');

        return response()->json(['message' => 'Photo saved.', 'data' => EmployeeRecords::present($e->fresh())]);
    }

    public function photo(int $id): BinaryFileResponse|JsonResponse
    {
        $e = $this->find($id);
        $disk = Storage::disk('local');
        if (! $e->photo_path || ! $disk->exists($e->photo_path)) {
            return response()->json(['message' => 'No photo.'], 404);
        }

        return response()->file($disk->path($e->photo_path), [
            'Content-Type' => str_ends_with(strtolower($e->photo_path), '.png') ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Full Aadhaar / PAN for an allowed admin (config employees.sensitive_admins), audited every time. */
    public function sensitive(Request $request, int $id): JsonResponse
    {
        $e = $this->find($id);
        if (! EmployeeRecords::canSeeSensitive($request->user())) {
            return response()->json(['message' => 'You are not allowed to view full Aadhaar and PAN numbers.'], 403);
        }
        $purpose = $request->query('purpose') === 'report' ? 'report' : 'view';
        EmployeeRecords::audit($e, 'sensitive_viewed', $request->user(), [], $purpose === 'report' ? 'Full Aadhaar / PAN included in a downloaded report' : 'Full Aadhaar / PAN viewed');

        return response()->json(['data' => ['aadhaar' => $e->aadhaar, 'pan' => $e->pan]], 200, ['Cache-Control' => 'no-store']);
    }

    public function audit(int $id): JsonResponse
    {
        $e = $this->find($id);

        return response()->json(['data' => $e->auditLogs()->limit(300)->get()->map(fn ($l) => [
            'id' => $l->id, 'event' => $l->event, 'summary' => $l->summary, 'changes' => $l->changes,
            'user' => $l->user_name, 'at' => $l->created_at?->setTimezone(Payroll::timezone())->format('Y-m-d H:i'),
        ])->values()]);
    }

    // ── Attendance ────────────────────────────────────────────────────────

    public function attendance(Request $request, int $id): JsonResponse
    {
        $e = $this->find($id);
        [$y, $m] = $this->yearMonth($request);

        return response()->json(['data' => Payroll::month($e, $y, $m) + ['advances' => $this->advanceSummary($e, $y, $m)]]);
    }

    /**
     * Save a month's attendance: Full Day Absent / Half Day Absent per date, or null to clear it (back to the default,
     * Full Day Present). Only employment working days can be set.
     */
    public function saveAttendance(Request $request, int $id): JsonResponse
    {
        $e = $this->findActive($id);
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:1900', 'max:2999'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'entries' => ['required', 'array', 'min:1', 'max:31'],
            'entries.*.date' => ['required', 'date_format:Y-m-d'],
            // Working days: only absences (null = back to Full Day Present). Sundays / declared holidays: only
            // Worked Full / Half Day (null = back to a holiday, not paid).
            'entries.*.status' => ['nullable', Rule::in([...EmployeeAttendance::ENTRY_STATUSES, ...EmployeeAttendance::HOLIDAY_WORK_STATUSES])],
        ]);
        $month = Payroll::month($e, (int) $data['year'], (int) $data['month']);
        $days = collect($month['days'])->keyBy('date');
        $why = [Payroll::NOT_EMPLOYED => 'is outside the employment period (before joining or after exit)'];
        foreach ($data['entries'] as $i => $row) {
            $d = $days->get($row['date']);
            if (! $d) {
                throw ValidationException::withMessages(["entries.$i.date" => CarbonImmutable::parse($row['date'])->format('d M Y').' is not in '.$month['label'].'.']);
            }
            $on = CarbonImmutable::parse($row['date'])->format('d M Y');
            if (! $d['editable']) {
                throw ValidationException::withMessages(["entries.$i.date" => $on.' '.$why[$d['kind']].': attendance cannot be entered.']);
            }
            $status = $row['status'] ?? null;
            if ($status !== null && $d['entry'] === 'absence' && ! in_array($status, EmployeeAttendance::ENTRY_STATUSES, true)) {
                throw ValidationException::withMessages(["entries.$i.status" => $on.' is a working day: choose Full Day Absent or Half Day Absent (blank = present).']);
            }
            if ($status !== null && $d['entry'] === 'holiday_work' && ! in_array($status, EmployeeAttendance::HOLIDAY_WORK_STATUSES, true)) {
                $what = $d['kind'] === Payroll::SUNDAY ? 'a Sunday' : 'a declared holiday';
                throw ValidationException::withMessages(["entries.$i.status" => "$on is $what: choose Worked Full Day or Worked Half Day if the employee worked (blank = holiday)."]);
            }
        }
        $changed = DB::transaction(function () use ($e, $data, $request) {
            $changed = [];
            foreach ($data['entries'] as $row) {
                $current = EmployeeAttendance::where('employee_id', $e->id)->whereDate('date', $row['date'])->lockForUpdate()->first();
                $old = $current?->status;
                $new = $row['status'] ?? null;
                if ($old === $new) {
                    continue;
                }
                if ($new === null) {
                    $current->delete();
                } elseif ($current) {
                    $current->update(['status' => $new, 'updated_by' => $request->user()->id]);
                } else {
                    EmployeeAttendance::create(['employee_id' => $e->id, 'date' => $row['date'], 'status' => $new, 'updated_by' => $request->user()->id]);
                }
                $changed[$row['date']] = ['old' => $old, 'new' => $new];
            }
            if ($changed) {
                EmployeeRecords::audit($e, 'attendance', $request->user(), $changed,
                    count($changed).' day'.(count($changed) === 1 ? '' : 's').' changed in '.CarbonImmutable::create((int) $data['year'], (int) $data['month'], 1)->format('F Y'));
            }

            return $changed;
        });
        $y = (int) $data['year'];
        $m = (int) $data['month'];

        return response()->json([
            'message' => $changed ? 'Attendance saved ('.count($changed).' day'.(count($changed) === 1 ? '' : 's').').' : 'No changes to save.',
            'data' => Payroll::month($e, $y, $m) + ['advances' => $this->advanceSummary($e, $y, $m)],
        ]);
    }

    // ── Advances ──────────────────────────────────────────────────────────

    public function advances(int $id): JsonResponse
    {
        $e = $this->find($id);

        return response()->json(['data' => $this->advanceList($e)]);
    }

    public function storeAdvance(Request $request, int $id): JsonResponse
    {
        $e = $this->findActive($id);
        $data = $this->advanceRules($request);
        DB::transaction(function () use ($e, $data, $request) {
            $a = EmployeeAdvance::create($data + ['employee_id' => $e->id, 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
            $this->assertLedgerBalance($e);
            EmployeeRecords::audit($e, 'advance_added', $request->user(), ['advance_'.$a->id => ['old' => null, 'new' => $this->advanceText($a)]],
                EmployeeAdvance::LABELS[$a->type].' recorded: ₹'.number_format((float) $a->amount, 2).' on '.$a->date->format('d M Y'));
        });

        return response()->json(['message' => $data['type'] === EmployeeAdvance::REPAID ? 'Advance paid back recorded.' : 'Advance added.', 'data' => $this->advanceList($e)], 201);
    }

    public function updateAdvance(Request $request, int $id, int $advance): JsonResponse
    {
        $e = $this->findActive($id);
        $a = EmployeeAdvance::where('employee_id', $e->id)->findOrFail($advance);
        $data = $this->advanceRules($request);
        DB::transaction(function () use ($e, $a, $data, $request) {
            $old = $this->advanceText($a);
            $a->update($data + ['updated_by' => $request->user()->id]);
            $this->assertLedgerBalance($e);
            if ($old !== $this->advanceText($a)) {
                EmployeeRecords::audit($e, 'advance_updated', $request->user(), ['advance_'.$a->id => ['old' => $old, 'new' => $this->advanceText($a)]], 'Advance corrected');
            }
        });

        return response()->json(['message' => 'Advance updated.', 'data' => $this->advanceList($e)]);
    }

    public function destroyAdvance(Request $request, int $id, int $advance): JsonResponse
    {
        $e = $this->findActive($id);
        $a = EmployeeAdvance::where('employee_id', $e->id)->findOrFail($advance);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500', self::NO_HTML]])['reason'] ?? null;
        DB::transaction(function () use ($e, $a, $request, $reason) {
            $a->forceFill(['deleted_by' => $request->user()->id])->save();
            $a->delete();
            $this->assertLedgerBalance($e);
            EmployeeRecords::audit($e, 'advance_removed', $request->user(), ['advance_'.$a->id => ['old' => $this->advanceText($a), 'new' => null]],
                'Advance removed'.($reason ? ': '.$reason : ''));
        });

        return response()->json(['message' => 'Advance removed (kept in the audit history).', 'data' => $this->advanceList($e)]);
    }

    // ── Holiday Calendar (company holidays, shared with Action Hub's working calendar) ──

    public function holidays(Request $request): JsonResponse
    {
        $year = (int) ($request->validate(['year' => ['nullable', 'integer', 'min:1900', 'max:2999']])['year'] ?? now(Payroll::timezone())->year);

        return response()->json(['data' => $this->holidayList($year), 'year' => $year]);
    }

    public function storeHoliday(Request $request): JsonResponse
    {
        $data = $this->holidayRules($request, null);
        $h = Holiday::create($data + ['created_by' => $request->user()->id]);
        ActionHub::refresh(); // Action Hub "Get Ready" dates use the same company holidays
        Log::info('Holiday added', ['date' => $h->date->format('Y-m-d'), 'by' => $request->user()->id]);

        return response()->json(['message' => 'Holiday saved.', 'data' => $this->holidayList((int) $h->date->format('Y'))], 201);
    }

    public function updateHoliday(Request $request, Holiday $holiday): JsonResponse
    {
        $data = $this->holidayRules($request, $holiday);
        $holiday->update($data);
        ActionHub::refresh();
        Log::info('Holiday updated', ['id' => $holiday->id, 'by' => $request->user()->id]);

        return response()->json(['message' => 'Holiday updated.', 'data' => $this->holidayList((int) $holiday->date->format('Y'))]);
    }

    public function destroyHoliday(Request $request, Holiday $holiday): JsonResponse
    {
        $year = (int) $holiday->date->format('Y');
        Log::info('Holiday removed', ['date' => $holiday->date->format('Y-m-d'), 'name' => $holiday->name, 'by' => $request->user()->id]);
        $holiday->delete();
        ActionHub::refresh();

        return response()->json(['message' => 'Holiday removed.', 'data' => $this->holidayList($year)]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function config(Request $request): array
    {
        return [
            'id_prefix' => config('employees.id_prefix', 'PV-EID'),
            'payment_modes' => config('employees.payment_modes'),
            'blood_groups' => config('employees.blood_groups'),
            // The largest photo the server can actually receive (also PHP's upload limits): the page scales photos down to it.
            'photo_max_kb' => self::photoMaxKb(),
            'can_see_sensitive' => EmployeeRecords::canSeeSensitive($request->user()),
            // The options an admin can choose (absences); every other working day is Full Day Present by default.
            'attendance_statuses' => collect(EmployeeAttendance::ENTRY_STATUSES)->map(fn ($key) => ['key' => $key, 'label' => EmployeeAttendance::LABELS[$key]])->values(),
            // Sundays / declared holidays: blank = holiday; these record that the employee worked (paid on top).
            'holiday_work_statuses' => collect(EmployeeAttendance::HOLIDAY_WORK_STATUSES)->map(fn ($key) => ['key' => $key, 'label' => EmployeeAttendance::LABELS[$key]])->values(),
            'attendance_labels' => EmployeeAttendance::LABELS,
            'advance_types' => collect(EmployeeAdvance::TYPES)->map(fn ($key) => ['key' => $key, 'label' => EmployeeAdvance::LABELS[$key]])->values(),
            'today' => now(Payroll::timezone())->toDateString(),
        ];
    }

    /** config employees.photo_max_kb, but never more than PHP accepts (upload_max_filesize, post_max_size less a margin). */
    private static function photoMaxKb(): int
    {
        $ini = function (string $key): ?int {
            $v = trim((string) ini_get($key));
            if ($v === '' || $v === '0' || $v === '-1') {
                return null;
            }
            $n = (float) $v;
            $unit = strtolower(substr($v, -1));

            return (int) floor(match ($unit) { 'g' => $n * 1048576, 'm' => $n * 1024, 'k' => $n, default => $n / 1024 });
        };
        $limits = array_filter([(int) config('employees.photo_max_kb', 2048), $ini('upload_max_filesize'), ($p = $ini('post_max_size')) ? $p - 64 : null]);

        return max(64, (int) min($limits));
    }

    private function find(int $id): Employee
    {
        return Employee::withTrashed()->findOrFail($id);
    }

    private function findActive(int $id): Employee
    {
        $e = $this->find($id);
        if ($e->trashed()) {
            abort(response()->json(['message' => 'This employee is in Deleted Employees. Restore them before making changes.'], 422));
        }

        return $e;
    }

    private function findDeleted(int $id): Employee
    {
        $e = $this->find($id);
        if (! $e->trashed()) {
            abort(response()->json(['message' => 'This employee is active.'], 422));
        }

        return $e;
    }

    private function validated(Request $request, ?Employee $e): array
    {
        $digits = fn ($v) => $v === null ? null : preg_replace('/[\s\-]+/', '', (string) $v);
        $request->merge(array_filter([
            'phone' => $request->has('phone') ? $digits($request->input('phone')) : null,
            'family_contact' => $request->has('family_contact') ? $digits($request->input('family_contact')) : null,
            'alternate_contact' => $request->has('alternate_contact') ? $digits($request->input('alternate_contact')) : null,
            'aadhaar' => $request->has('aadhaar') ? $digits($request->input('aadhaar')) : null,
            'pan' => $request->has('pan') ? mb_strtoupper(trim((string) $request->input('pan'))) : null,
        ], fn ($v) => $v !== null));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', self::NO_HTML],
            'address' => ['nullable', 'string', 'max:500', self::NO_HTML],
            'phone' => ['nullable', 'string', self::PHONE],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before:today'],
            'aadhaar' => ['nullable', 'string', 'regex:/^[2-9]\d{11}$/'],
            'pan' => ['nullable', 'string', 'regex:/^[A-Z]{5}\d{4}[A-Z]$/'],
            'date_of_joining' => ['required', 'date_format:Y-m-d', 'after:1950-01-01', 'before:2100-01-01'],
            'date_of_exit' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_of_joining', 'before:2100-01-01'],
            'role' => ['required', 'string', 'max:80', self::NO_HTML],
            'monthly_salary' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'blood_group' => ['nullable', Rule::in(config('employees.blood_groups'))],
            'father_name' => ['nullable', 'string', 'max:120', self::NO_HTML],
            'family_contact' => ['nullable', 'string', self::PHONE],
            'alternate_contact' => ['nullable', 'string', self::PHONE],
        ], [
            'phone.regex' => 'Enter a valid 10-digit mobile number.', 'family_contact.regex' => 'Enter a valid 10-digit mobile number.',
            'alternate_contact.regex' => 'Enter a valid 10-digit mobile number.',
            'aadhaar.regex' => 'Enter the 12-digit Aadhaar number.', 'pan.regex' => 'Enter the PAN in the format ABCDE1234F.',
            'date_of_exit.after_or_equal' => 'The date of exit cannot be before the date of joining.',
        ]);
        $settingSensitive = ($data['aadhaar'] ?? '') !== '' || ($data['pan'] ?? '') !== '';
        if ($settingSensitive && ! EmployeeRecords::canSeeSensitive($request->user())) {
            abort(response()->json(['message' => 'You are not allowed to enter or change Aadhaar and PAN numbers.'], 403));
        }

        return $data;
    }

    /** Non-sensitive fields (empty strings saved as null). */
    private function fields(array $d): array
    {
        $keys = ['name', 'address', 'phone', 'date_of_birth', 'date_of_joining', 'date_of_exit', 'role', 'monthly_salary', 'blood_group', 'father_name', 'family_contact', 'alternate_contact'];

        return collect($keys)->mapWithKeys(fn ($k) => [$k => array_key_exists($k, $d) && $d[$k] !== '' ? $d[$k] : null])
            ->map(fn ($v, $k) => is_string($v) ? trim($v) : $v)->all();
    }

    /** Aadhaar / PAN: set only when given (blank = keep the saved number). Stored encrypted + last four. */
    private function setSensitive(Employee $e, array $d): void
    {
        if (($d['aadhaar'] ?? '') !== '') {
            $e->aadhaar = $d['aadhaar'];
            $e->aadhaar_last4 = substr($d['aadhaar'], -4);
        }
        if (($d['pan'] ?? '') !== '') {
            $e->pan = $d['pan'];
            $e->pan_last4 = substr($d['pan'], -4);
        }
    }

    /** The audit log only notes that Aadhaar / PAN changed — never the numbers. */
    private function sensitiveChanges(array $d): array
    {
        return array_filter([
            'aadhaar' => ($d['aadhaar'] ?? '') !== '' ? ['old' => 'hidden', 'new' => 'changed'] : null,
            'pan' => ($d['pan'] ?? '') !== '' ? ['old' => 'hidden', 'new' => 'changed'] : null,
        ]);
    }

    /** Attendance already recorded must stay inside the employment period (current joining / exit dates). */
    private function guardAttendanceWindow(Employee $e): void
    {
        $previous = $e->periods()->get();
        $outside = EmployeeAttendance::where('employee_id', $e->id)
            ->where(fn ($q) => $q->whereDate('date', '<', $e->date_of_joining)->when($e->date_of_exit, fn ($q) => $q->orWhereDate('date', '>', $e->date_of_exit)))
            ->orderBy('date')->get()
            ->reject(fn ($a) => $previous->contains(fn ($p) => $a->date->betweenIncluded($p->joined_on, $p->exited_on)))
            ->first();
        if ($outside) {
            throw ValidationException::withMessages(['date_of_exit' => 'Attendance is recorded on '.$outside->date->format('d M Y').', outside these dates. Clear that attendance first, or keep the dates around it.']);
        }
    }

    private function yearMonth(Request $request): array
    {
        $now = now(Payroll::timezone());
        $d = $request->validate(['year' => ['nullable', 'integer', 'min:1900', 'max:2999'], 'month' => ['nullable', 'integer', 'min:1', 'max:12']]);

        return [(int) ($d['year'] ?? $now->year), (int) ($d['month'] ?? $now->month)];
    }

    private function advanceRules(Request $request): array
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            // Advance Paid (money given) or Advance Paid Back (money returned).
            'type' => ['required', Rule::in(EmployeeAdvance::TYPES)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'reason' => ['required', 'string', 'max:500', self::NO_HTML],
            'payment_mode' => ['required', Rule::in(config('employees.payment_modes'))],
            'remarks' => ['nullable', 'string', 'max:1000', self::NO_HTML],
        ], ['type.required' => 'Choose Advance Paid or Advance Paid Back.']);

        return $data;
    }

    private function advanceText(EmployeeAdvance $a): string
    {
        return sprintf('%s · %s · ₹%s · %s · %s%s', $a->date->format('Y-m-d'), EmployeeAdvance::LABELS[$a->type] ?? $a->type, number_format((float) $a->amount, 2), $a->payment_mode, $a->reason, $a->remarks ? ' · '.$a->remarks : '');
    }

    /**
     * The ledger in date order with the running outstanding balance (Advance Paid − Advance Paid Back).
     *
     * @return list<array{0: EmployeeAdvance, 1: float}>
     */
    private function ledger(Employee $e): array
    {
        $balance = 0.0;
        $out = [];
        foreach (EmployeeAdvance::where('employee_id', $e->id)->orderBy('date')->orderBy('id')->get() as $a) {
            $balance = round($balance + ($a->type === EmployeeAdvance::REPAID ? -1 : 1) * (float) $a->amount, 2);
            $out[] = [$a, $balance];
        }

        return $out;
    }

    /** Paid back can never be more than was given up to that date (checked inside the save's transaction). */
    private function assertLedgerBalance(Employee $e): void
    {
        foreach ($this->ledger($e) as [$a, $balance]) {
            if ($balance < 0) {
                throw ValidationException::withMessages(['amount' => 'Advance Paid Back cannot be more than the outstanding advance: on '.$a->date->format('d M Y').' the balance would be −₹'.number_format(-$balance, 2).'.']);
            }
        }
    }

    private function advanceList(Employee $e): array
    {
        $ledger = $this->ledger($e);
        $paid = $repaid = 0.0;
        foreach ($ledger as [$a]) {
            if ($a->type === EmployeeAdvance::REPAID) {
                $repaid += (float) $a->amount;
            } else {
                $paid += (float) $a->amount;
            }
        }

        return [
            // Newest first, each with the outstanding balance after it.
            'rows' => collect(array_reverse($ledger))->map(fn ($r) => [
                'id' => $r[0]->id, 'date' => $r[0]->date->format('Y-m-d'), 'type' => $r[0]->type, 'amount' => (float) $r[0]->amount,
                'balance' => $r[1], 'reason' => $r[0]->reason, 'payment_mode' => $r[0]->payment_mode, 'remarks' => $r[0]->remarks,
            ])->values()->all(),
            'total' => round($paid, 2),            // Advance Paid (all time)
            'total_repaid' => round($repaid, 2),   // Advance Paid Back (all time)
            'outstanding' => round($paid - $repaid, 2),
            'count' => count($ledger),
        ];
    }

    /** Advances for the payroll view / report: this month and in total (shown separately, never deducted). */
    private function advanceSummary(Employee $e, int $y, int $m): array
    {
        $start = CarbonImmutable::create($y, $m, 1, 0, 0, 0, Payroll::timezone());
        $q = EmployeeAdvance::where('employee_id', $e->id);
        $month = (clone $q)->whereBetween('date', [$start->toDateString(), $start->endOfMonth()->toDateString()]);

        $sum = fn ($query, string $type) => round((float) (clone $query)->where('type', $type)->sum('amount'), 2);
        $paid = $sum($q, EmployeeAdvance::PAID);
        $repaid = $sum($q, EmployeeAdvance::REPAID);

        return [
            'month_total' => $sum($month, EmployeeAdvance::PAID),        // Advance Paid this month
            'month_repaid' => $sum($month, EmployeeAdvance::REPAID),     // Advance Paid Back this month
            'month_count' => (clone $month)->count(),
            'month_rows' => (clone $month)->orderBy('date')->orderBy('id')->get()->map(fn ($a) => ['date' => $a->date->format('Y-m-d'), 'type' => $a->type, 'amount' => (float) $a->amount, 'reason' => $a->reason, 'payment_mode' => $a->payment_mode])->all(),
            'total' => $paid,
            'total_repaid' => $repaid,
            'outstanding' => round($paid - $repaid, 2),
            'count' => (clone $q)->count(),
        ];
    }

    private function holidayRules(Request $request, ?Holiday $h): array
    {
        return $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:3000-01-01', Rule::unique('action_hub_holidays', 'date')->ignore($h?->id)],
            'name' => ['required', 'string', 'max:120', self::NO_HTML],
            'description' => ['nullable', 'string', 'max:500', self::NO_HTML],
        ], ['date.unique' => 'That date is already in the holiday calendar.']);
    }

    private function holidayList(int $year): array
    {
        return Holiday::whereYear('date', $year)->orderBy('date')->get()->map(fn (Holiday $h) => [
            'id' => $h->id, 'date' => $h->date->format('Y-m-d'), 'name' => $h->name, 'description' => $h->description,
            'is_sunday' => Payroll::isWeeklyOff(CarbonImmutable::parse($h->date->format('Y-m-d'))),
        ])->values()->all();
    }
}
