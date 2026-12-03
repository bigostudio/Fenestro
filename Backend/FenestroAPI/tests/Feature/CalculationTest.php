<?php

namespace Tests\Feature;

use App\Models\Calculation\CalcAudit;
use App\Models\Calculation\CalcMonth;
use App\Models\User;
use App\Support\Calculation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Invoice & Quotation → Calculation: Super Admin only, partners, projects, months, carry-forward, snapshots. */
class CalculationTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Linked projects offer their Analytics months up to the current month (2026-12-02); the scenarios below run
        // months up to early 2027, so the clock is set after them.
        $this->travelTo(\Carbon\CarbonImmutable::parse('2028-01-15 10:00', 'Asia/Kolkata'));
        $this->super = User::create(['name' => 'Owner Admin', 'email' => 'owner@example.test', 'phone' => '9000000011', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
        $this->super->forceFill(['is_super_admin' => true])->save();
        $this->admin = User::create(['name' => 'Other Admin', 'email' => 'other@example.test', 'phone' => '9000000012', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
    }

    private function api(string $method, string $url, array $data = [], ?User $as = null)
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');

        return $this->withToken(auth('api')->login($as ?? $this->super))->json($method, '/api/admin/calculation'.$url, $data);
    }

    private function samplePartners(string $from = '2026-11', array $over = []): array
    {
        $rows = [['name' => 'AK', 'pct' => '58'], ['name' => 'AR', 'pct' => '20'], ['name' => 'RK', 'pct' => '12'], ['name' => 'PK', 'pct' => '10']];

        return ['effective_from' => $from, 'partners' => $over ?: $rows];
    }

    /** A fictional Analytics project (Customer & Orders record), then its calculation started from it (2026-12-02). */
    private function project(string $name, string $start): int
    {
        // The calculation starts in the Analytics project's confirmed month, so the order is confirmed in $start.
        return $this->api('POST', '/projects', ['order_code' => $this->order($name, 'Fictional Customer', $start.'-02')->code])->assertCreated()
            ->assertJsonPath('data.start_month', $start)->json('data.id');
    }

    private function order(string $project, string $customer = 'Fictional Customer', string $confirmed = '2026-11-02'): \App\Models\OrderManagement\Order
    {
        static $n = 0;
        $n++;
        $o = new \App\Models\OrderManagement\Order;
        $o->forceFill(['code' => sprintf('PV-2611-%03d', $n), 'customer' => $customer, 'project' => $project, 'confirmed' => $confirmed,
            'sft' => 100, 'rate' => 1000, 'tax' => 18, 'written_off' => 'No', 'statuses' => ['comm' => 'YET TO SHARE']])->save();

        return $o;
    }

    private function month(int $project, string $month): array
    {
        return $this->api('POST', "/projects/$project/months", ['month' => $month])->assertCreated()->json('data');
    }

    private function save(int $monthId, array $over = [])
    {
        return $this->api('PUT', "/months/$monthId", array_merge([
            'sft' => '5000', 'rate' => '400', 'sold' => null, 'sold_manual' => false, 'received' => '930000',
            'unrecovered' => '200000', 'profit_pct' => null, 'profit_manual' => false, 'deduction_pct' => '30', 'partner_override' => null,
        ], $over));
    }

    private function money(array $rows, string $key): array
    {
        return array_map(fn ($r) => $r[$key], $rows);
    }

    public function test_only_the_super_admin_can_reach_any_calculation_route(): void
    {
        $this->api('GET', '/access')->assertOk();

        $pid = $this->project('Fictional Tower A', '2026-11');
        $mid = $this->month($pid, '2026-11')['id'];

        $routes = [['GET', '/access'], ['GET', '/partners'], ['POST', '/partners'], ['GET', '/projects'], ['POST', '/projects'],
            ['GET', '/analytics-projects'],
            ['GET', "/projects/$pid"], ['PUT', "/projects/$pid"], ['POST', "/projects/$pid/months"], ['GET', "/months/$mid"],
            ['PUT', "/months/$mid"], ['POST', "/months/$mid/finalize"], ['POST', "/months/$mid/reopen"]];
        foreach ($routes as [$m, $u]) {
            $this->api($m, $u, ['name' => 'X', 'start_month' => '2026-12'], $this->admin)->assertNotFound();
        }

        // Not signed in, and a referral partner: no access either.
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->withoutToken()->getJson('/api/admin/calculation/projects')->assertUnauthorized();
        $partner = User::create(['name' => 'Ref Partner', 'phone' => '9000000013', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->api('GET', '/projects', [], $partner)->assertForbidden();

        // A deactivated Super Admin loses access immediately.
        $this->super->update(['is_active' => 0]);
        $this->api('GET', '/access')->assertForbidden();
        $this->super->update(['is_active' => 1]);

        // Nothing was changed by the refused calls.
        $this->assertSame(1, CalcMonth::count());
        $this->assertSame('draft', CalcMonth::first()->status);

        // The other admin's existing modules still work.
        $this->withToken(auth('api')->login($this->admin))->getJson('/api/admin/billing-documents')->assertOk();
    }

    public function test_super_admin_command_keeps_one_super_admin(): void
    {
        $this->artisan('admin:super-admin', ['id' => $this->admin->id])->assertSuccessful();
        $this->assertTrue($this->admin->fresh()->is_super_admin);
        $this->assertFalse($this->super->fresh()->is_super_admin);

        $partner = User::create(['name' => 'Ref Partner', 'phone' => '9000000014', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->artisan('admin:super-admin', ['id' => $partner->id])->assertFailed();
        $this->artisan('admin:super-admin', ['id' => $this->admin->id, '--revoke' => true])->assertSuccessful();
        $this->assertSame(0, User::where('is_super_admin', true)->count());
    }

    public function test_partners_can_be_added_renamed_changed_and_removed(): void
    {
        $r = $this->api('POST', '/partners', $this->samplePartners())->assertOk();
        $this->assertSame(Calculation::PCT_100, $r->json('versions.0.total'));
        $ids = array_column($r->json('versions.0.items'), 'partner_id', 'name');

        // Rename AK, change percentages, remove PK, add a new partner; effective from January.
        $r = $this->api('POST', '/partners', ['effective_from' => '2027-01', 'partners' => [
            ['id' => $ids['AK'], 'name' => 'AK Sharma', 'pct' => '50'], ['id' => $ids['AR'], 'name' => 'AR', 'pct' => '20'],
            ['id' => $ids['RK'], 'name' => 'RK', 'pct' => '12'], ['name' => 'NP', 'pct' => '18'],
        ]])->assertOk();
        $this->assertCount(2, $r->json('versions'));
        $partners = collect($r->json('partners'))->keyBy('id');
        $this->assertSame('AK Sharma', $partners[$ids['AK']]['name']);
        $this->assertTrue($partners[$ids['PK']]['removed']);
        // The November version keeps the names and percentages it had.
        $nov = collect($r->json('versions'))->firstWhere('effective_from', '2026-11');
        $this->assertSame(['AK', 'AR', 'RK', 'PK'], array_column($nov['items'], 'name'));

        // A total other than 100% is saved with a clear warning.
        $r = $this->api('POST', '/partners', $this->samplePartners('2027-02', [['name' => 'AK Sharma', 'pct' => '60'], ['name' => 'AR', 'pct' => '20']]))->assertOk();
        $this->assertStringContainsString('must total exactly 100%', $r->json('message'));

        $this->api('POST', '/partners', $this->samplePartners('2027-03', [['name' => 'X', 'pct' => '50'], ['name' => 'x', 'pct' => '50']]))->assertStatus(422);
        $this->api('POST', '/partners', $this->samplePartners('2027-03', [['name' => 'X', 'pct' => '100.5']]))->assertStatus(422);
        $this->assertGreaterThanOrEqual(3, CalcAudit::whereNull('project_id')->count());
    }

    public function test_november_reference_example_is_exact(): void
    {
        $this->api('POST', '/partners', $this->samplePartners())->assertOk();
        $pid = $this->project('Project A', '2026-11');
        $m = $this->month($pid, '2026-11');
        $r = $this->save($m['id'])->assertOk()->json('data.result');

        $this->assertSame(200000000, $r['sold']);          // ₹20,00,000
        $this->assertSame(465000, $r['profit_pct']);       // 46.5%
        $this->assertSame(9300000, $r['profit']);          // ₹93,000
        $this->assertSame(['AK', 'AR', 'RK', 'PK'], $this->money($r['partners'], 'name'));
        $this->assertSame([5394000, 1860000, 1116000, 930000], $this->money($r['partners'], 'gross'));
        $this->assertSame([1618200, 558000, 334800, 279000], $this->money($r['partners'], 'deduction'));
        $this->assertSame([3775800, 1302000, 781200, 651000], $this->money($r['partners'], 'final'));
        $this->assertSame(['pct' => 1000000, 'gross' => 9300000, 'deduction' => 2790000, 'final' => 6510000], $r['totals']);
        $this->assertSame([], $r['problems']);

        $f = $this->api('POST', "/months/{$m['id']}/finalize")->assertOk()->json('data');
        $this->assertSame('final', $f['status']);
        $this->assertSame(6510000, $f['result']['totals']['final']);
        $this->save($m['id'])->assertStatus(409);   // locked
    }

    public function test_finalizing_needs_partners_totalling_100_percent_and_all_inputs(): void
    {
        $this->api('POST', '/partners', $this->samplePartners('2026-11', [['name' => 'AK', 'pct' => '58'], ['name' => 'AR', 'pct' => '20']]))->assertOk();
        $pid = $this->project('Project A', '2026-11');
        $m = $this->month($pid, '2026-11');
        $this->save($m['id'], ['received' => null])->assertOk();
        $problems = $this->api('POST', "/months/{$m['id']}/finalize")->assertStatus(422)->json('problems');
        $keys = array_column($problems, 'key');
        $this->assertContains('partners', $keys);
        $this->assertContains('received', $keys);
        $this->assertSame('draft', CalcMonth::find($m['id'])->status);
    }

    public function test_manual_profit_and_different_deduction_and_partner_override(): void
    {
        $this->api('POST', '/partners', $this->samplePartners())->assertOk();
        $pid = $this->project('Project A', '2026-11');
        $m = $this->month($pid, '2026-11');
        $r = $this->save($m['id'], ['profit_manual' => true, 'profit_pct' => '20', 'deduction_pct' => '25.5'])->assertOk()->json('data');
        $this->assertTrue($r['inputs']['profit_manual']);
        $this->assertSame(465000, $r['result']['profit_pct_auto']);
        $this->assertSame(200000, $r['result']['profit_pct']);
        $this->assertSame(4000000, $r['result']['profit']);                       // ₹40,000
        $this->assertSame(2320000, $r['result']['partners'][0]['gross']);          // 58% = ₹23,200
        $this->assertSame(591600, $r['result']['partners'][0]['deduction']);       // 25.5% = ₹5,916
        $this->assertSame(1728400, $r['result']['partners'][0]['final']);

        // This month only: other partner percentages.
        $ids = array_column($r['partners'], 'partner_id');
        $r = $this->save($m['id'], ['partner_override' => [
            ['partner_id' => $ids[0], 'pct' => '40'], ['partner_id' => $ids[1], 'pct' => '30'], ['partner_id' => $ids[2], 'pct' => '20'], ['partner_id' => $ids[3], 'pct' => '10'],
        ]])->assertOk()->json('data');
        $this->assertSame('override', $r['partner_source']['type']);
        $this->assertSame(3720000, $r['result']['partners'][0]['gross']);          // 40% of ₹93,000 (auto 46.5% again)
    }

    public function test_paise_rounding_is_exact_and_any_leftover_is_shown(): void
    {
        $this->api('POST', '/partners', $this->samplePartners('2026-11', [['name' => 'A', 'pct' => '33.3333'], ['name' => 'B', 'pct' => '33.3333'], ['name' => 'C', 'pct' => '33.3334']]))->assertOk();
        $pid = $this->project('Project R', '2026-11');
        $m = $this->month($pid, '2026-11');
        $r = $this->save($m['id'], ['sft' => '1234.56', 'rate' => '399.99', 'received' => '100000.01', 'unrecovered' => '33333.33'])->assertOk()->json('data.result');
        $this->assertSame(49381165, $r['sold']);                 // 1234.56 × 399.99 = 493811.6544 → ₹4,93,811.65
        $this->assertSame($r['profit'], $r['totals']['gross'] + $r['rounding_difference']);
        foreach ($r['partners'] as $p) {
            $this->assertSame($p['gross'] - $p['deduction'], $p['final']);
        }
    }

    public function test_project_a_carries_forward_and_project_b_starts_independently(): void
    {
        $this->api('POST', '/partners', $this->samplePartners())->assertOk();
        $a = $this->project('Project A', '2026-11');
        $nov = $this->month($a, '2026-11');
        $this->save($nov['id'])->assertOk();
        $this->api('POST', "/months/{$nov['id']}/finalize")->assertOk();

        // December of Project A: carried forward from November, remaining 53.5%.
        $dec = $this->month($a, '2026-12');
        $this->assertSame('200000.00', $dec['inputs']['unrecovered_paise']);
        $this->assertSame('5000', $dec['inputs']['sft_centi']);
        $this->assertNull($dec['inputs']['received_paise']);
        $this->assertSame(535000, $dec['remaining_before']);
        $this->assertSame('2026-11', $dec['previous']['month']);

        $d = $this->save($dec['id'], ['received' => null, 'profit_manual' => true, 'profit_pct' => '20'])->assertOk()->json('data.result');
        $this->assertSame(4000000, $d['profit']);                                  // ₹40,000
        $this->assertSame([2320000, 800000, 480000, 400000], $this->money($d['partners'], 'gross'));
        $this->assertSame(['pct' => 1000000, 'gross' => 4000000, 'deduction' => 1200000, 'final' => 2800000], $d['totals']);
        $this->assertSame(335000, $d['remaining_after']);
        $this->assertSame([], $d['warnings']);

        // More than the remaining % is a warning, not a block.
        $w = $this->save($dec['id'], ['received' => null, 'profit_manual' => true, 'profit_pct' => '60'])->assertOk()->json('data.result');
        $this->assertSame('remaining', $w['warnings'][0]['key']);
        $this->save($dec['id'], ['received' => null, 'profit_manual' => true, 'profit_pct' => '20'])->assertOk();

        // November is untouched.
        $n = $this->api('GET', "/months/{$nov['id']}")->assertOk()->json('data');
        $this->assertSame('final', $n['status']);
        $this->assertSame(9300000, $n['result']['profit']);

        // Project B starts in December with nothing from Project A.
        $b = $this->project('Project B', '2026-12');
        $bdec = $this->month($b, '2026-12');
        $this->assertNull($bdec['previous']);
        $this->assertSame(1000000, $bdec['remaining_before']);
        $this->assertNull($bdec['inputs']['unrecovered_paise']);
        $this->assertNull($bdec['inputs']['sft_centi']);
        $this->assertSame('30', $bdec['inputs']['deduction_pct']);

        $list = collect($this->api('GET', '/projects')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame(335000, $list['Project A']['remaining_pct']);
        $this->assertSame(1000000, $list['Project B']['remaining_pct']);
        $this->assertSame(2, $list['Project A']['months_count']);
        $this->assertSame(1, $list['Project B']['months_count']);

        // December's profit % is entered manually, so it can be finalized without an amount received.
        $this->api('POST', "/months/{$dec['id']}/finalize")->assertOk()->assertJsonPath('data.result.totals.final', 2800000);

        // One calculation per project and month; not before the project starts.
        $this->api('POST', "/projects/$a/months", ['month' => '2026-12'])->assertStatus(422);
        $this->api('POST', "/projects/$b/months", ['month' => '2026-11'])->assertStatus(422);
    }

    public function test_finalized_months_ignore_later_partner_and_deduction_changes_and_reopen_needs_a_reason(): void
    {
        $r = $this->api('POST', '/partners', $this->samplePartners())->assertOk();
        $ids = array_column($r->json('versions.0.items'), 'partner_id', 'name');
        $a = $this->project('Project A', '2026-11');
        $nov = $this->month($a, '2026-11');
        $this->save($nov['id'])->assertOk();
        $before = $this->api('POST', "/months/{$nov['id']}/finalize")->assertOk()->json('data.result');

        // Replace the November version itself and add a December version.
        $this->api('POST', '/partners', ['effective_from' => '2026-11', 'partners' => [
            ['id' => $ids['AK'], 'name' => 'AK Renamed', 'pct' => '70'], ['id' => $ids['AR'], 'name' => 'AR', 'pct' => '30'],
        ]])->assertOk();
        $this->api('POST', '/partners', ['effective_from' => '2026-12', 'partners' => [['id' => $ids['AK'], 'name' => 'AK Renamed', 'pct' => '100']]])->assertOk();

        $after = $this->api('GET', "/months/{$nov['id']}")->assertOk()->json('data');
        $this->assertSame($before, $after['result']);
        $this->assertSame(['AK', 'AR', 'RK', 'PK'], array_column($after['partners'], 'name'));

        // A draft December follows the December version.
        $dec = $this->month($a, '2026-12');
        $this->assertSame(['AK Renamed'], array_column($dec['partners'], 'name'));

        // Reopen: a reason is required; the finalized percentages are kept, values unchanged.
        $this->api('POST', "/months/{$nov['id']}/reopen", ['reason' => ''])->assertStatus(422);
        $re = $this->api('POST', "/months/{$nov['id']}/reopen", ['reason' => 'Correct the received amount'])->assertOk()->json('data');
        $this->assertSame('draft', $re['status']);
        $this->assertSame('override', $re['partner_source']['type']);
        $this->assertSame($before['totals'], $re['result']['totals']);
        $this->assertTrue(CalcAudit::where('month_id', $nov['id'])->where('action', 'reopened')->exists());

        // Audit trail: who and what.
        $audit = $this->api('GET', "/months/{$nov['id']}")->json('data.audit');
        $this->assertSame(['reopened', 'finalized', 'month_saved', 'month_created'], array_column($audit, 'action'));
        $this->assertSame('Owner Admin', $audit[0]['user_name']);
    }

    public function test_saving_reopening_preserves_values(): void
    {
        $this->api('POST', '/partners', $this->samplePartners())->assertOk();
        $a = $this->project('Project A', '2026-11');
        $m = $this->month($a, '2026-11');
        $this->save($m['id'], ['sold_manual' => true, 'sold' => '1999999.99', 'notes' => 'Fictional note'])->assertOk();
        $g = $this->api('GET', "/months/{$m['id']}")->assertOk()->json('data');
        $this->assertTrue($g['inputs']['sold_manual']);
        $this->assertSame('1999999.99', $g['inputs']['sold_paise']);
        $this->assertSame('930000.00', $g['inputs']['received_paise']);
        $this->assertSame('Fictional note', $g['inputs']['notes']);
        $this->assertSame(199999999, $g['result']['sold']);
        $this->assertSame('No changes to save.', $this->save($m['id'], ['sold_manual' => true, 'sold' => '1999999.99', 'notes' => 'Fictional note'])->json('message'));
    }

    /** Three sets: Nov 2026 (58/20/12/10), Dec 2026 (50/30/10/10), Jan 2027 (40/40/10/10). Returns [effective_from => id]. */
    private function threeVersions(): array
    {
        $r = $this->api('POST', '/partners', $this->samplePartners())->assertOk();
        $ids = array_column($r->json('versions.0.items'), 'partner_id', 'name');
        $set = fn ($a, $b, $c, $d) => [['id' => $ids['AK'], 'name' => 'AK', 'pct' => $a], ['id' => $ids['AR'], 'name' => 'AR', 'pct' => $b],
            ['id' => $ids['RK'], 'name' => 'RK', 'pct' => $c], ['id' => $ids['PK'], 'name' => 'PK', 'pct' => $d]];
        $this->api('POST', '/partners', ['effective_from' => '2026-12', 'partners' => $set('50', '30', '10', '10')])->assertOk();
        $r = $this->api('POST', '/partners', ['effective_from' => '2027-01', 'partners' => $set('40', '40', '10', '10')])->assertOk();

        return array_column($r->json('versions'), 'id', 'effective_from');
    }

    public function test_deleting_one_unused_percentage_set_keeps_the_others_and_is_audited(): void
    {
        $v = $this->threeVersions();
        $before = collect($this->api('GET', '/partners')->json('versions'))->keyBy('effective_from');

        $impact = $this->api('GET', "/partners/{$v['2027-01']}/delete-impact")->assertOk()->json('data');
        $this->assertSame([], $impact['drafts']);
        $this->assertNull($impact['blocked']);
        $this->assertSame('2026-12', $impact['fallback_effective_from']);

        $r = $this->api('DELETE', "/partners/{$v['2027-01']}")->assertOk();
        $this->assertStringContainsString('January 2027 deleted', $r->json('message'));
        $after = collect($r->json('versions'))->keyBy('effective_from');
        $this->assertSame(['2026-12', '2026-11'], $after->keys()->all());
        $this->assertSame($before['2026-12'], $after['2026-12']);
        $this->assertSame($before['2026-11'], $after['2026-11']);

        // Audit: who (name + email), when, which month and the previous allocation; kept after the set is gone.
        $a = CalcAudit::where('action', 'partners_deleted')->sole();
        $this->assertSame('Owner Admin', $a->user_name);
        $this->assertSame('owner@example.test', $a->user_email);
        $this->assertNotNull($a->created_at);
        $this->assertStringContainsString('effective from January 2027 (AK 40%, AR 40%, RK 10%, PK 10%; total 100%)', $a->summary);
        $this->assertSame('2027-01', $a->changes['deleted']['effective_from']);
        $this->assertSame(['name' => 'Owner Admin', 'email' => 'owner@example.test'], array_intersect_key($a->changes['deleted_by'], array_flip(['name', 'email'])));
        $listed = collect($r->json('audit'))->firstWhere('action', 'partners_deleted');
        $this->assertSame('owner@example.test', $listed['user_email']);

        // Partners themselves are never deleted.
        $this->assertSame(4, \App\Models\Calculation\CalcPartner::count());
        $this->api('DELETE', "/partners/{$v['2027-01']}")->assertNotFound();
    }

    public function test_deleting_a_set_keeps_finalized_months_and_moves_drafts_only_after_confirmation(): void
    {
        $v = $this->threeVersions();
        $a = $this->project('Project A', '2026-11');
        $dec = $this->month($a, '2026-12');
        $this->save($dec['id'])->assertOk();
        $final = $this->api('POST', "/months/{$dec['id']}/finalize")->assertOk()->json('data');   // Dec finalized on the Dec set
        $jan = $this->month($a, '2027-01');
        $this->save($jan['id'], ['received' => null, 'profit_manual' => true, 'profit_pct' => '10'])->assertOk(); // Jan draft on the Jan set
        $b = $this->project('Project B', '2027-01');
        $bjan = $this->month($b, '2027-01');
        $this->save($bjan['id'], ['partner_override' => array_map(fn ($p) => ['partner_id' => $p['partner_id'], 'pct' => '25'], $bjan['partners'])])->assertOk(); // month-only

        // Jan set: one draft (Project A Jan) falls back to the Dec set; Project B (month-only %) is not affected.
        $impact = $this->api('GET', "/partners/{$v['2027-01']}/delete-impact")->json('data');
        $this->assertCount(1, $impact['drafts']);
        $this->assertSame($jan['id'], $impact['drafts'][0]['month_id']);
        $this->assertSame('2026-12', $impact['fallback_effective_from']);
        $ak = $impact['drafts'][0]['partners'][0];
        $this->assertSame(['AK', 400000, 500000], [$ak['name'], $ak['pct_before'], $ak['pct_after']]);
        $janBefore = $this->api('GET', "/months/{$jan['id']}")->json('data.result');

        // Without confirmation nothing is deleted.
        $this->api('DELETE', "/partners/{$v['2027-01']}")->assertStatus(409)->assertJsonPath('impact.drafts.0.month_id', $jan['id']);
        $this->assertSame(3, \App\Models\Calculation\CalcPartnerVersion::count());

        $this->api('DELETE', "/partners/{$v['2027-01']}", ['confirm_drafts' => true])->assertOk();
        $janAfter = $this->api('GET', "/months/{$jan['id']}")->json('data');
        $this->assertSame(['type' => 'version', 'effective_from' => '2026-12'], $janAfter['partner_source']);
        $this->assertSame($janBefore['profit'], $janAfter['result']['profit']);
        $this->assertSame([50, 30, 10, 10], array_map(fn ($p) => $p['pct'] / 10000, $janAfter['result']['partners']));
        $this->assertSame($impact['drafts'][0]['final_after'], $janAfter['result']['totals']['final']);
        $this->assertSame('partners_fallback', $janAfter['audit'][0]['action']);
        $this->assertStringContainsString('AK 40% → 50%', $janAfter['audit'][0]['summary']);
        $this->assertSame('override', $this->api('GET', "/months/{$bjan['id']}")->json('data.partner_source.type'));

        // Delete the Dec set too: the finalized December calculation is exactly unchanged.
        $this->api('DELETE', "/partners/{$v['2026-12']}", ['confirm_drafts' => true])->assertOk();
        $decAfter = $this->api('GET', "/months/{$dec['id']}")->json('data');
        $this->assertSame($final['result'], $decAfter['result']);
        $this->assertSame($final['partners'], $decAfter['partners']);
        $this->assertSame('final', $decAfter['status']);
        $this->assertStringContainsString('1 finalized calculation(s) unchanged', CalcAudit::where('action', 'partners_deleted')->latest('id')->first()->summary);
    }

    public function test_deleting_the_only_set_used_by_a_draft_is_refused(): void
    {
        $r = $this->api('POST', '/partners', $this->samplePartners())->assertOk();
        $vid = $r->json('versions.0.id');
        $a = $this->project('Project A', '2026-11');
        $this->month($a, '2026-11');
        $impact = $this->api('GET', "/partners/$vid/delete-impact")->json('data');
        $this->assertNotNull($impact['blocked']);
        $this->api('DELETE', "/partners/$vid", ['confirm_drafts' => true])->assertStatus(422);
        $this->assertSame(1, \App\Models\Calculation\CalcPartnerVersion::count());
        $this->assertSame(0, CalcAudit::where('action', 'partners_deleted')->count());
    }

    public function test_other_admins_cannot_see_or_delete_percentage_sets(): void
    {
        $v = $this->threeVersions();
        $this->api('GET', "/partners/{$v['2027-01']}/delete-impact", [], $this->admin)->assertNotFound();
        $this->api('DELETE', "/partners/{$v['2027-01']}", ['confirm_drafts' => true], $this->admin)->assertNotFound();
        $this->assertSame(3, \App\Models\Calculation\CalcPartnerVersion::count());
        $this->assertSame(0, CalcAudit::where('action', 'partners_deleted')->count());
    }
}
