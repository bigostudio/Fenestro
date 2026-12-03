<?php

namespace Tests\Feature;

use App\Models\ActionHub\Holiday;
use App\Models\Employees\Employee;
use App\Models\Employees\EmployeeAdvance;
use App\Models\Employees\EmployeeAttendance;
use App\Models\Employees\EmployeeAuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Insights → Employee Records & Payroll. November 2026 has 30 days and five Sundays (1, 8, 15, 22, 29), so
 * W = 25 working days without declared holidays.
 */
class EmployeePayrollTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // After November 2026, so the November checks below see a finished month (future days are not counted yet).
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Asia/Kolkata')->utc());
        $this->admin = User::create(['name' => 'Payroll Admin', 'email' => 'payroll@example.test', 'phone' => '9000000001', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
    }

    private function api(string $method, string $url, array $data = [], ?User $as = null)
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');

        return $this->withToken(auth('api')->login($as ?? $this->admin))->json($method, '/api/admin'.$url, $data);
    }

    private function employee(array $over = [], int $status = 201)
    {
        return $this->api('POST', '/employees', $over + [
            'name' => 'Ravi Demo', 'address' => '12 Test Street, Channapatna', 'phone' => '9000080001', 'date_of_birth' => '1990-05-04',
            'aadhaar' => '2345 6789 0123', 'pan' => 'abcde1234f', 'date_of_joining' => '2026-01-01', 'role' => 'Fabricator',
            'monthly_salary' => 25000, 'blood_group' => 'B+', 'father_name' => 'Demo Father', 'family_contact' => '9000080002',
        ])->assertStatus($status);
    }

    private function mark(int $id, array $statuses, int $year = 2026, int $month = 11)
    {
        return $this->api('PUT', "/employees/$id/attendance", ['year' => $year, 'month' => $month,
            'entries' => array_map(fn ($d, $s) => ['date' => $d, 'status' => $s], array_keys($statuses), $statuses)]);
    }

    /** Every working day of November 2026 (not a Sunday, not in $skip). */
    private function workingDates(array $skip = []): array
    {
        $out = [];
        for ($d = CarbonImmutable::parse('2026-11-01'); $d->month === 11; $d = $d->addDay()) {
            if ($d->dayOfWeek !== 0 && ! in_array($d->toDateString(), $skip, true)) {
                $out[] = $d->toDateString();
            }
        }

        return $out;
    }

    public function test_ids_increment_and_sensitive_numbers_are_encrypted_masked_and_only_shown_on_an_audited_request(): void
    {
        $a = $this->employee()->json('data');
        $b = $this->employee(['name' => 'Second Demo', 'aadhaar' => null, 'pan' => null])->json('data');
        $this->assertSame(['PV-EID-001', 'PV-EID-002'], [$a['employee_code'], $b['employee_code']]);

        // Masked everywhere; never in the API shape; encrypted in the database.
        $this->assertSame(['XXXX XXXX 0123', 'XXXXXX234F'], [$a['aadhaar_masked'], $a['pan_masked']]);
        $this->assertArrayNotHasKey('aadhaar', $a);
        $raw = DB::table('employees')->where('id', $a['id'])->first();
        $this->assertStringNotContainsString('234567890123', (string) $raw->aadhaar);
        $this->assertStringNotContainsString('ABCDE1234F', (string) $raw->pan);
        $this->assertSame('234567890123', Employee::find($a['id'])->aadhaar);
        $this->assertStringNotContainsString('234567890123', $this->api('GET', '/employees')->getContent());

        // Full numbers only on request, audited (and never written into the audit log itself).
        $this->api('GET', "/employees/{$a['id']}/sensitive")->assertOk()->assertJsonPath('data.aadhaar', '234567890123')->assertJsonPath('data.pan', 'ABCDE1234F');
        $this->assertTrue(EmployeeAuditLog::where('employee_id', $a['id'])->where('event', 'sensitive_viewed')->exists());
        $this->assertStringNotContainsString('234567890123', json_encode(EmployeeAuditLog::all()->toArray()));

        // Allow-list: another admin sees masked values only and cannot set the numbers.
        config(['employees.sensitive_admins' => ['someone-else@example.test']]);
        $this->api('GET', "/employees/{$a['id']}/sensitive")->assertForbidden();
        $this->api('PUT', "/employees/{$b['id']}", ['name' => 'Second Demo', 'date_of_joining' => '2026-01-01', 'role' => 'Helper', 'monthly_salary' => 12000, 'aadhaar' => '345678901234'])->assertForbidden();
        $this->assertFalse($this->api('GET', '/employees')->json('config.can_see_sensitive'));

        // Validation.
        $this->employee(['aadhaar' => '1234'], 422)->assertJsonValidationErrors('aadhaar');
        $this->employee(['pan' => 'ABC123'], 422)->assertJsonValidationErrors('pan');
        $this->employee(['phone' => '12345'], 422)->assertJsonValidationErrors('phone');
        $this->employee(['date_of_exit' => '2025-12-31'], 422)->assertJsonValidationErrors('date_of_exit');
    }

    public function test_only_admins_can_reach_employee_records(): void
    {
        $id = $this->employee()->json('data.id');
        $partner = User::create(['name' => 'Partner', 'phone' => '9000000002', 'password' => 'Correct-Horse-9!', 'role' => 'referral_partner', 'is_active' => 1]);
        foreach ([['GET', '/employees'], ['GET', "/employees/$id"], ['GET', "/employees/$id/sensitive"], ['GET', "/employees/$id/attendance"], ['GET', '/employee-holidays']] as [$m, $u]) {
            $this->assertContains($this->api($m, $u, [], $partner)->status(), [401, 403], $u);
        }
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->assertContains($this->json('GET', '/api/admin/employees')->getStatusCode(), [401, 403]); // no token
    }

    public function test_photo_upload_accepts_png_and_jpg_only_and_is_served_to_admins_only(): void
    {
        $id = $this->employee()->json('data.id');
        $png = UploadedFile::fake()->image('face.png', 200, 240);
        $this->api('POST', "/employees/$id/photo", ['photo' => $png])->assertOk()->assertJsonPath('data.has_photo', true);
        $this->api('GET', "/employees/$id/photo")->assertOk()->assertHeader('Content-Type', 'image/png');
        // JPG / JPEG are accepted too, stored as .jpg and served as image/jpeg; the old photo is replaced.
        foreach (['face.jpg', 'face.jpeg'] as $name) {
            $this->api('POST', "/employees/$id/photo", ['photo' => UploadedFile::fake()->image($name, 200, 240)])->assertOk();
            $this->api('GET', "/employees/$id/photo")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        }
        $this->assertStringEndsWith('.jpg', Employee::find($id)->photo_path);
        // The limit the page uses never exceeds what PHP itself accepts (the page scales photos down to it).
        $max = $this->api('GET', '/employees')->json('config.photo_max_kb');
        $phpKb = (int) ini_get('upload_max_filesize') * (str_ends_with(strtoupper((string) ini_get('upload_max_filesize')), 'M') ? 1024 : 1);
        $this->assertLessThanOrEqual(min(2048, $phpKb ?: 2048), $max);
        // Other formats and renamed files are refused.
        $this->api('POST', "/employees/$id/photo", ['photo' => UploadedFile::fake()->image('face.gif', 200, 240)])->assertStatus(422);
        $this->api('POST', "/employees/$id/photo", ['photo' => UploadedFile::fake()->create('fake.png', 10, 'image/png')])->assertStatus(422);
        $this->api('POST', "/employees/$id/photo", ['photo' => UploadedFile::fake()->create('fake.jpg', 10, 'image/jpeg')])->assertStatus(422);
        $this->api('POST', "/employees/$id/photo", ['photo' => UploadedFile::fake()->image('big.png', 200, 200)->size(5000)])->assertStatus(422);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards(); // a request without any login
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->assertContains($this->json('GET', "/api/admin/employees/$id/photo")->getStatusCode(), [401, 403]); // no token: never served
        $this->assertCount(1, Storage::disk('local')->allFiles('employee-photos'));
    }

    public function test_salary_rates_exclude_sundays_and_declared_holidays_and_full_attendance_pays_the_full_salary(): void
    {
        $id = $this->employee()->json('data.id');
        $s = $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->assertOk()->json('data.summary');
        $this->assertEquals([25, 1000, 500], [$s['working_days'], $s['salary_per_day'], $s['salary_per_half_day']]);

        // A declared holiday: 24 working days, blocked for every employee, rates recalculated.
        $this->api('POST', '/employee-holidays', ['date' => '2026-11-14', 'name' => 'Demo Festival', 'description' => 'Company holiday'])->assertCreated();
        $this->api('POST', '/employee-holidays', ['date' => '2026-11-14', 'name' => 'Duplicate'])->assertStatus(422)->assertJsonValidationErrors('date');
        $month = $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data');
        $this->assertSame(24, $month['summary']['working_days']);
        $this->assertEqualsWithDelta(1041.67, $month['summary']['salary_per_day'], 0.001);
        $byDate = collect($month['days'])->keyBy('date');
        $this->assertSame(['holiday', 'holiday_work', 'Demo Festival', null], [$byDate['2026-11-14']['kind'], $byDate['2026-11-14']['entry'], $byDate['2026-11-14']['holiday'], $byDate['2026-11-14']['status']]);
        $this->assertSame(['sunday', 'holiday_work', 'Sun'], [$byDate['2026-11-01']['kind'], $byDate['2026-11-01']['entry'], $byDate['2026-11-01']['weekday']]);

        // Sundays and holidays cannot take an absence (only a "worked" exception); working days cannot take "worked".
        $this->mark($id, ['2026-11-08' => 'full_absent'])->assertStatus(422)->assertJsonValidationErrors('entries.0.status');
        $this->mark($id, ['2026-11-14' => 'half_absent'])->assertStatus(422);
        $this->mark($id, ['2026-11-02' => 'worked_full'])->assertStatus(422)->assertJsonValidationErrors('entries.0.status');
        // Only absences are recorded (presence is the default).
        $this->mark($id, ['2026-11-02' => 'full_present'])->assertStatus(422)->assertJsonValidationErrors('entries.0.status');
        $this->mark($id, ['2026-11-02' => 'half_present'])->assertStatus(422);

        // No record on any working day = Full Day Present → exactly the monthly salary (Sundays / holidays never deducted).
        $s = $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data.summary');
        $this->assertSame([24, 24, 0, 25000.0, 0.0], [$s['worked_full_days'], $s['present_by_default_days'], $s['absent_full_days'], (float) $s['payable_salary'], (float) $s['deductions']]);
        $this->assertSame([5, 1], [$s['total_sundays'], $s['total_holidays']]);
        $this->assertTrue(collect($this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data.days'))->firstWhere('date', '2026-11-02')['default_present']);

        // Full Day Absent deducts one day, Half Day Absent half a day.
        $s = $this->mark($id, ['2026-11-02' => 'full_absent', '2026-11-04' => 'half_absent'])->assertOk()->json('data.summary');
        $this->assertSame([22, 1, 1, 1], [$s['worked_full_days'], $s['worked_half_days'], $s['absent_full_days'], $s['absent_half_days']]);
        // 22.5 paid units of 24: 25000 × 22.5 / 24 = 23,437.50; deductions 1.5 units = 1,562.50.
        $this->assertSame([22.5, 23437.5, 1562.5], [(float) $s['paid_day_units'], (float) $s['payable_salary'], (float) $s['deductions']]);
        // Clearing an absence returns the day to the default (present).
        $s = $this->mark($id, ['2026-11-04' => null])->assertOk()->json('data.summary');
        $this->assertSame([23.0, 0], [(float) $s['paid_day_units'], $s['absent_half_days']]);

        // Earlier records are kept as they are: Full Day Present = 1, Half Day Present = ½.
        EmployeeAttendance::create(['employee_id' => $id, 'date' => '2026-11-05', 'status' => 'full_present']);
        EmployeeAttendance::create(['employee_id' => $id, 'date' => '2026-11-06', 'status' => 'half_present']);
        $s = $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data.summary');
        $this->assertSame([22.5, 1, 1], [(float) $s['paid_day_units'], $s['half_present_records'], $s['worked_half_days']]);
        $this->assertSame(23437.5, (float) $s['payable_salary']);

        // Removing the holiday recalculates: the day becomes a working day (present by default).
        $hid = Holiday::where('date', '2026-11-14')->value('id');
        $this->api('DELETE', "/employee-holidays/$hid")->assertOk();
        $s = $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data.summary');
        $this->assertSame([25, 0, 23.5], [$s['working_days'], $s['total_holidays'], (float) $s['paid_day_units']]);

        // Salary change recalculates too.
        $this->api('PUT', "/employees/$id", ['name' => 'Ravi Demo', 'date_of_joining' => '2026-01-01', 'role' => 'Fabricator', 'monthly_salary' => 30000])->assertOk();
        $this->assertEquals(1200, $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data.summary.salary_per_day'));
        $this->assertTrue(EmployeeAuditLog::where('employee_id', $id)->where('event', 'salary_changed')->exists());
        $this->assertTrue(EmployeeAuditLog::where('employee_id', $id)->where('event', 'attendance')->exists());
    }

    public function test_attendance_starts_at_joining_and_stops_at_exit(): void
    {
        $id = $this->employee(['date_of_joining' => '2026-11-11', 'date_of_exit' => '2026-11-25'])->json('data.id');
        $month = $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data');
        $days = collect($month['days'])->keyBy('date');
        $this->assertSame('not_employed', $days['2026-11-10']['kind']);
        $this->assertSame('working', $days['2026-11-11']['kind']);
        $this->assertSame('not_employed', $days['2026-11-26']['kind']);
        $this->mark($id, ['2026-11-10' => 'full_absent'])->assertStatus(422);
        $this->mark($id, ['2026-11-26' => 'full_absent'])->assertStatus(422);
        // A mid-month joiner is paid only for the employment days (present by default); Sundays before joining are not counted.
        $s = $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data.summary');
        $this->assertSame([13, 2, 13, 13], [$s['employment_working_days'], $s['total_sundays'], $s['worked_full_days'], $s['present_by_default_days']]);
        $this->assertSame(13000.0, (float) $s['payable_salary']); // 25000 × 13 / 25
        $this->mark($id, ['2026-11-24' => 'full_absent'])->assertOk();
        // Exit cannot move before recorded attendance.
        $this->api('PUT', "/employees/$id", ['name' => 'Ravi Demo', 'date_of_joining' => '2026-11-11', 'date_of_exit' => '2026-11-20', 'role' => 'Fabricator', 'monthly_salary' => 25000])
            ->assertStatus(422)->assertJsonValidationErrors('date_of_exit');
        // January … December are all available.
        foreach (range(1, 12) as $m) {
            $this->api('GET', "/employees/$id/attendance?year=2026&month=$m")->assertOk()->assertJsonPath('data.month', $m);
        }
    }

    public function test_any_typed_year_gives_the_right_calendar_including_leap_years(): void
    {
        $id = $this->employee(['date_of_joining' => '1990-01-01'])->json('data.id');
        $feb = fn (int $y) => $this->api('GET', "/employees/$id/attendance?year=$y&month=2")->assertOk()->json('data');
        // Leap years: 2028 and 2000 have 29 February; 2100 and 1900 do not (century rule).
        foreach ([2028 => 29, 2024 => 29, 2000 => 29, 2026 => 28, 2100 => 28, 2400 => 29] as $y => $days) {
            $this->assertCount($days, $feb($y)['days'], "February $y");
        }
        // Weekdays: 29 Feb 2028 is a Tuesday; 1 Feb 2100 is a Monday; 29 Feb 2000 was a Tuesday.
        $this->assertSame(['2028-02-29', 'Tue'], [collect($feb(2028)['days'])->last()['date'], collect($feb(2028)['days'])->last()['weekday']]);
        $this->assertSame('Mon', $feb(2100)['days'][0]['weekday']);
        $this->assertSame('Tue', collect($feb(2000)['days'])->last()['weekday']);
        // Working days follow the calendar: February 2028 has 4 Sundays (6, 13, 20, 27) → 25 working days.
        $s = $feb(2028)['summary'];
        $this->assertSame([25, 25, 0.0], [$s['working_days'], $s['upcoming_working_days'], (float) $s['payable_salary']]); // still in the future
        $this->assertSame(1000.0, (float) $s['salary_per_day']);
        // Absences can be recorded on 29 February of a leap year (in advance: planned until the date arrives).
        $this->mark($id, ['2028-02-29' => 'full_absent'], 2028, 2)->assertOk()->assertJsonPath('data.summary.planned_absent_full_days', 1);
        $this->travelTo(CarbonImmutable::parse('2028-03-01 10:00', 'Asia/Kolkata')->utc());
        $s = $feb(2028)['summary'];
        $this->assertSame([1, 0, 24000.0], [$s['absent_full_days'], $s['upcoming_working_days'], (float) $s['payable_salary']]);
        // Out-of-range years are refused clearly.
        $this->api('GET', "/employees/$id/attendance?year=1899&month=2")->assertStatus(422);
        $this->api('GET', "/employees/$id/attendance?year=3000&month=2")->assertStatus(422);
    }

    public function test_future_dates_are_not_counted_until_they_arrive_and_absences_can_be_planned(): void
    {
        // Today is Thu 19 Nov 2026. November 2026: 25 working days (Sundays 1, 8, 15, 22, 29); 1,000 a day.
        $this->travelTo(CarbonImmutable::parse('2026-11-19 10:00', 'Asia/Kolkata')->utc());
        $id = $this->employee()->json('data.id');
        $month = fn () => $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->assertOk()->json('data');
        $m = $month();
        $days = collect($m['days'])->keyBy('date');
        // Today and earlier: present by default. After today: no default, nothing counted.
        $this->assertSame([false, true], [$days['2026-11-19']['future'], $days['2026-11-19']['default_present']]);
        $this->assertSame([true, false, true], [$days['2026-11-20']['future'], $days['2026-11-20']['default_present'], $days['2026-11-20']['editable']]);
        $this->assertSame(['sunday', 'holiday_work', false], [$days['2026-11-22']['kind'], $days['2026-11-22']['entry'], $days['2026-11-22']['default_present']]); // Sundays stay holidays
        $s = $m['summary'];
        // 1–19 Nov: 16 working days worked; 20–30 Nov: 9 upcoming working days.
        $this->assertSame([16, 16, 9, 16.0, 16000.0, 0.0, '2026-11-19'], [$s['worked_full_days'], $s['present_by_default_days'], $s['upcoming_working_days'], (float) $s['paid_day_units'], (float) $s['payable_salary'], (float) $s['deductions'], $s['as_of']]);

        // Pre-planned absences on future dates are saved but not deducted (or paid) yet.
        $s = $this->mark($id, ['2026-11-24' => 'full_absent', '2026-11-25' => 'half_absent'])->assertOk()->json('data.summary');
        $this->assertSame([0, 0, 1, 1, 16000.0, 0.0], [$s['absent_full_days'], $s['absent_half_days'], $s['planned_absent_full_days'], $s['planned_absent_half_days'], (float) $s['payable_salary'], (float) $s['deductions']]);

        // The dates arrive: the planned absences now count.
        $this->travelTo(CarbonImmutable::parse('2026-11-25 18:00', 'Asia/Kolkata')->utc());
        $s = $month()['summary'];
        // 1–25 Nov: 21 working days; 1 full + 1 half absence → 19.5 units.
        $this->assertSame([1, 1, 0, 0, 4, 19.5, 19500.0, 1500.0], [$s['absent_full_days'], $s['absent_half_days'], $s['planned_absent_full_days'], $s['planned_absent_half_days'], $s['upcoming_working_days'], (float) $s['paid_day_units'], (float) $s['payable_salary'], (float) $s['deductions']]);

        // The employee came after all on the 24th: clearing the absence makes it a present day.
        $s = $this->mark($id, ['2026-11-24' => null])->assertOk()->json('data.summary');
        $this->assertSame([0, 20.5, 20500.0], [$s['absent_full_days'], (float) $s['paid_day_units'], (float) $s['payable_salary']]);
        $this->assertTrue(collect($month()['days'])->firstWhere('date', '2026-11-24')['default_present']);

        // Month over: full attendance apart from the half day pays 25000 × 24.5 / 25.
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Asia/Kolkata')->utc());
        $this->assertSame(24500.0, (float) $month()['summary']['payable_salary']);
    }

    public function test_alternate_contact_number_is_added_edited_validated_and_audited(): void
    {
        $id = $this->employee(['alternate_contact' => '90000 80003'])->assertJsonPath('data.alternate_contact', '9000080003')->json('data.id');
        $this->assertSame('9000080003', $this->api('GET', "/employees/$id")->json('data.alternate_contact'));
        $base = ['name' => 'Ravi Demo', 'date_of_joining' => '2026-01-01', 'role' => 'Fabricator', 'monthly_salary' => 25000, 'family_contact' => '9000080002'];
        $this->api('PUT', "/employees/$id", $base + ['alternate_contact' => '12345'])->assertStatus(422)->assertJsonValidationErrors('alternate_contact');
        $this->api('PUT', "/employees/$id", $base + ['alternate_contact' => '9000080004'])->assertOk()->assertJsonPath('data.alternate_contact', '9000080004');
        $this->assertTrue(EmployeeAuditLog::where('employee_id', $id)->where('summary', 'like', '%lternate%')->exists() || EmployeeAuditLog::where('employee_id', $id)->get()->contains(fn ($l) => str_contains(json_encode($l->changes), 'alternate_contact')));
        // Optional: clearing it saves an empty value; the family contact is untouched.
        $e = $this->api('PUT', "/employees/$id", $base + ['alternate_contact' => ''])->assertOk()->json('data');
        $this->assertSame([null, '9000080002'], [$e['alternate_contact'], $e['family_contact']]);
    }

    public function test_advance_ledger_tracks_paid_and_paid_back_with_an_outstanding_balance_and_never_touches_salary(): void
    {
        $id = $this->employee()->json('data.id');
        $entry = fn (string $date, string $type, float $amount, string $method = 'POST', string $url = '') => $this->api($method, "/employees/$id/advances$url",
            ['date' => $date, 'type' => $type, 'amount' => $amount, 'reason' => $type === 'paid' ? 'Festival' : 'Repayment', 'payment_mode' => 'Cash', 'remarks' => 'Demo']);

        $entry('2026-11-03', 'paid', 5000)->assertCreated();
        $list = $entry('2026-11-10', 'repaid', 1500)->assertCreated()->assertJsonPath('message', 'Advance paid back recorded.')->json('data');
        $this->assertSame([5000.0, 1500.0, 3500.0, 2], [(float) $list['total'], (float) $list['total_repaid'], (float) $list['outstanding'], $list['count']]);
        // Newest first, each row with the outstanding balance after it.
        $this->assertSame([['repaid', 3500.0], ['paid', 5000.0]], array_map(fn ($r) => [$r['type'], (float) $r['balance']], $list['rows']));

        // Paying back more than is outstanding, or before the advance was given, is refused (nothing saved).
        $entry('2026-11-12', 'repaid', 3500.01)->assertStatus(422)->assertJsonValidationErrors('amount');
        $entry('2026-11-01', 'repaid', 100)->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->assertSame(2, EmployeeAdvance::where('employee_id', $id)->count());
        // Exactly the outstanding amount clears the balance.
        $list = $entry('2026-11-20', 'repaid', 3500)->assertCreated()->json('data');
        $this->assertSame(0.0, (float) $list['outstanding']);

        // Correcting or removing the advance given cannot leave more paid back than given.
        $given = EmployeeAdvance::where('employee_id', $id)->where('type', 'paid')->first();
        $entry('2026-11-03', 'paid', 4000, 'PUT', '/'.$given->id)->assertStatus(422);
        $this->api('DELETE', "/employees/$id/advances/{$given->id}", ['reason' => 'test'])->assertStatus(422);
        $this->assertNull(EmployeeAdvance::find($given->id)->deleted_at);
        $this->assertSame(5000.0, (float) EmployeeAdvance::find($given->id)->amount);
        // A correction that keeps the balance valid is saved and audited.
        $entry('2026-11-03', 'paid', 6000, 'PUT', '/'.$given->id)->assertOk()->assertJsonPath('data.outstanding', 1000);
        $this->assertTrue(EmployeeAuditLog::where('employee_id', $id)->where('event', 'advance_added')->where('summary', 'like', 'Advance Paid Back recorded%')->exists());

        // Completely separate from attendance and salary: full attendance still pays exactly the monthly salary.
        $data = $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data');
        $this->assertSame([25000.0, 0.0], [(float) $data['summary']['payable_salary'], (float) $data['summary']['deductions']]);
        $this->assertSame([6000.0, 5000.0, 1000.0], [(float) $data['advances']['month_total'], (float) $data['advances']['month_repaid'], (float) $data['advances']['outstanding']]);
    }

    public function test_work_on_a_sunday_or_holiday_is_paid_per_employee_without_double_counting(): void
    {
        // November 2026 with a declared holiday on Sat 14: W = 24 working days → 25000 / 24 = 1,041.67 a day.
        $this->api('POST', '/employee-holidays', ['date' => '2026-11-14', 'name' => 'Demo Festival'])->assertCreated();
        $a = $this->employee()->json('data.id');
        $b = $this->employee(['name' => 'Second Demo', 'phone' => '9000080011'])->json('data.id');

        // Employee A worked the full Sunday 8th and half of the holiday; employee B stayed off on both.
        $s = $this->mark($a, ['2026-11-08' => 'worked_full', '2026-11-14' => 'worked_half'])->assertOk()->json('data.summary');
        $this->assertSame([24, 1, 1, 1.5, 1562.5], [$s['working_days'], $s['holiday_worked_full_days'], $s['holiday_worked_half_days'], (float) $s['holiday_work_units'], (float) $s['holiday_work_pay']]);
        // 24 working days + 1.5 days of holiday work = 25.5 units → 25000 × 25.5 / 24 = 26,562.50 (no deductions).
        $this->assertSame([25.5, 26562.5, 0.0], [(float) $s['paid_day_units'], (float) $s['payable_salary'], (float) $s['deductions']]);
        // Worked full days on working days are unchanged; the holiday work is shown on its own.
        $this->assertSame([24, 0, 5, 1], [$s['worked_full_days'], $s['worked_half_days'], $s['total_sundays'], $s['total_holidays']]);
        $sb = $this->api('GET', "/employees/$b/attendance?year=2026&month=11")->json('data.summary');
        $this->assertSame([0, 0, 25000.0], [$sb['holiday_worked_full_days'], $sb['holiday_worked_half_days'], (float) $sb['payable_salary']]);
        $daysA = collect($this->api('GET', "/employees/$a/attendance?year=2026&month=11")->json('data.days'))->keyBy('date');
        $daysB = collect($this->api('GET', "/employees/$b/attendance?year=2026&month=11")->json('data.days'))->keyBy('date');
        $this->assertSame(['worked_half', null], [$daysA['2026-11-14']['status'], $daysB['2026-11-14']['status']]); // same date, different outcomes

        // Saving the same day again never adds a second record (one per employee and date): no double payment.
        $this->mark($a, ['2026-11-08' => 'worked_full'])->assertOk();
        $s = $this->mark($a, ['2026-11-14' => 'worked_full'])->assertOk()->json('data.summary');
        $this->assertSame([2, 0, 27083.33], [$s['holiday_worked_full_days'], $s['holiday_worked_half_days'], (float) $s['payable_salary']]);
        $this->assertSame(1, EmployeeAttendance::where('employee_id', $a)->whereDate('date', '2026-11-08')->count());

        // Clearing the exception makes it a holiday again (not paid).
        $s = $this->mark($a, ['2026-11-08' => null])->assertOk()->json('data.summary');
        $this->assertSame([1, 26041.67], [$s['holiday_worked_full_days'], (float) $s['payable_salary']]);

        // If the holiday is removed, the day becomes an ordinary working day: the "worked" record is ignored and the
        // day is paid once (present by default) — never twice.
        $hid = Holiday::where('date', '2026-11-14')->value('id');
        $this->api('DELETE', "/employee-holidays/$hid")->assertOk();
        $s = $this->api('GET', "/employees/$a/attendance?year=2026&month=11")->json('data.summary');
        $this->assertSame([25, 0, 1, 25.0, 25000.0], [$s['working_days'], $s['holiday_worked_full_days'], $s['ignored_records'], (float) $s['paid_day_units'], (float) $s['payable_salary']]);

        // Future Sundays: an exception can be planned; it counts only once the date arrives.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Asia/Kolkata')->utc());
        $s = $this->mark($b, ['2026-11-22' => 'worked_half'])->assertOk()->json('data.summary');
        $this->assertSame([1, 0], [$s['planned_holiday_work_days'], $s['holiday_worked_half_days']]);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', 'Asia/Kolkata')->utc());
        $s = $this->api('GET', "/employees/$b/attendance?year=2026&month=11")->json('data.summary');
        $this->assertSame([0, 1, 500.0], [$s['planned_holiday_work_days'], $s['holiday_worked_half_days'], (float) $s['holiday_work_pay']]);
    }

    public function test_advances_are_totalled_corrected_and_removed_with_audit_and_never_change_payroll(): void
    {
        $id = $this->employee()->json('data.id'); // no absences: every working day is present by default
        $add = fn ($d, $amt) => $this->api('POST', "/employees/$id/advances", ['date' => $d, 'type' => 'paid', 'amount' => $amt, 'reason' => 'Festival', 'payment_mode' => 'UPI', 'remarks' => 'Demo']);
        $add('2026-11-05', 2000)->assertCreated();
        $add('2026-11-12', 1500.5)->assertCreated();
        $list = $add('2026-10-20', 1000)->assertCreated()->json('data');
        $this->assertSame([3, 4500.5], [$list['count'], (float) $list['total']]);
        $this->api('POST', "/employees/$id/advances", ['date' => '2026-11-05', 'type' => 'paid', 'amount' => 0, 'reason' => 'x', 'payment_mode' => 'UPI'])->assertStatus(422);
        $this->api('POST', "/employees/$id/advances", ['date' => '2026-11-05', 'type' => 'paid', 'amount' => 10, 'reason' => 'x', 'payment_mode' => 'Gold'])->assertStatus(422);
        $this->api('POST', "/employees/$id/advances", ['date' => '2026-11-05', 'type' => 'loan', 'amount' => 10, 'reason' => 'x', 'payment_mode' => 'UPI'])->assertStatus(422)->assertJsonValidationErrors('type');

        $first = EmployeeAdvance::where('amount', 2000)->first();
        $this->api('PUT', "/employees/$id/advances/{$first->id}", ['date' => '2026-11-05', 'type' => 'paid', 'amount' => 2500, 'reason' => 'Festival', 'payment_mode' => 'Cash'])->assertOk()->assertJsonPath('data.total', 5000.5);
        $this->api('DELETE', "/employees/$id/advances/{$first->id}", ['reason' => 'Entered twice'])->assertOk()->assertJsonPath('data.total', 2500.5);
        $this->assertSoftDeleted('employee_advances', ['id' => $first->id]);
        $this->assertSame(['advance_added', 'advance_updated', 'advance_removed'], EmployeeAuditLog::where('employee_id', $id)->where('event', 'like', 'advance_%')->orderBy('id')->pluck('event')->unique()->values()->all());

        $data = $this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data');
        $this->assertSame(25000.0, (float) $data['summary']['payable_salary']); // advances never deducted automatically
        $this->assertSame([1500.5, 1, 2500.5], [(float) $data['advances']['month_total'], $data['advances']['month_count'], (float) $data['advances']['total']]);
    }

    public function test_delete_rehire_decision_and_restore_keep_every_record(): void
    {
        $id = $this->employee()->json('data.id');
        $this->mark($id, ['2026-11-02' => 'full_absent', '2026-11-03' => 'half_absent'])->assertOk();
        $this->api('POST', "/employees/$id/advances", ['date' => '2026-11-05', 'type' => 'paid', 'amount' => 3000, 'reason' => 'Medical', 'payment_mode' => 'Cash'])->assertCreated();

        // Delete needs a date of exit not before joining, nor before recorded attendance.
        $this->api('DELETE', "/employees/$id", [])->assertStatus(422)->assertJsonValidationErrors('date_of_exit');
        $this->api('DELETE', "/employees/$id", ['date_of_exit' => '2026-11-02'])->assertStatus(422);
        $this->api('DELETE', "/employees/$id", ['date_of_exit' => '2026-11-10', 'remarks' => 'Moved to another city'])->assertOk();
        $this->assertSoftDeleted('employees', ['id' => $id]);
        $this->assertSame([], $this->api('GET', '/employees')->json('data'));
        $deleted = $this->api('GET', '/employees?status=deleted')->json('data.0');
        $this->assertSame(['PV-EID-001', '2026-11-10', 'Moved to another city', null], [$deleted['employee_code'], $deleted['date_of_exit'], $deleted['exit_remarks'], $deleted['rehire_status']]);
        // Deleted employees are read-only until restored.
        $this->mark($id, ['2026-11-04' => 'full_absent'])->assertStatus(422);

        // Rehire: No needs a note; Restore needs Yes.
        $this->api('PUT', "/employees/$id/rehire-decision", ['decision' => 'no'])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->api('PUT', "/employees/$id/rehire-decision", ['decision' => 'no', 'note' => 'Repeated absence'])->assertOk()->assertJsonPath('data.rehire_note', 'Repeated absence');
        $this->api('POST', "/employees/$id/restore", ['date_of_joining' => '2026-11-16'])->assertStatus(422);
        $yes = $this->api('PUT', "/employees/$id/rehire-decision", ['decision' => 'yes'])->assertOk()->assertJsonPath('data.rehire_status', 'yes')->json('data');
        // Yes adds no remark or note of its own: the remarks shown are only what the admin typed.
        $this->assertSame(['Moved to another city', null], [$yes['exit_remarks'], $yes['rehire_note']]);
        $this->api('POST', "/employees/$id/restore", ['date_of_joining' => '2026-11-09'])->assertStatus(422)->assertJsonValidationErrors('date_of_joining');
        $back = $this->api('POST', "/employees/$id/restore", ['date_of_joining' => '2026-11-16'])->assertOk()->json('data');

        // Same ID and details, new joining date, previous period kept, attendance and advances intact.
        $this->assertSame(['PV-EID-001', 'Ravi Demo', '2026-11-16', null, false], [$back['employee_code'], $back['name'], $back['date_of_joining'], $back['date_of_exit'], $back['deleted']]);
        $this->assertSame([['joined_on' => '2026-01-01', 'exited_on' => '2026-11-10']], array_map(fn ($p) => ['joined_on' => $p['joined_on'], 'exited_on' => $p['exited_on']], $back['previous_periods']));
        $this->assertSame(2, EmployeeAttendance::where('employee_id', $id)->count());
        $this->assertSame(3000.0, (float) $back['advance_total']);
        $days = collect($this->api('GET', "/employees/$id/attendance?year=2026&month=11")->json('data.days'))->keyBy('date');
        $this->assertSame(['working', 'full_absent'], [$days['2026-11-02']['kind'], $days['2026-11-02']['status']]); // earlier period still shown
        $this->assertSame('not_employed', $days['2026-11-12']['kind']);                                               // gap between periods
        $this->assertSame('working', $days['2026-11-16']['kind']);
        $this->assertSame(1, Employee::withTrashed()->count());
        $this->assertSame(['created', 'attendance', 'advance_added', 'deleted', 'rehire_decision', 'rehire_decision', 'rehired'],
            EmployeeAuditLog::where('employee_id', $id)->orderBy('id')->pluck('event')->all());
    }
}
