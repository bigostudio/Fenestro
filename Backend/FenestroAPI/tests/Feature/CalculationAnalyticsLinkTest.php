<?php

namespace Tests\Feature;

use App\Models\Calculation\CalcAudit;
use App\Models\Calculation\CalcMonth;
use App\Models\Calculation\CalcProject;
use App\Models\OrderManagement\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Invoice & Quotation → Calculation linked to the Analytics projects (Customer & Orders), 2026-12-02. Fictional data. */
class CalculationAnalyticsLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = User::create(['name' => 'Owner Admin', 'email' => 'owner@example.test', 'phone' => '9000000011', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
        $this->super->forceFill(['is_super_admin' => true])->save();
    }

    private function api(string $method, string $url, array $data = [])
    {
        return $this->withToken(auth('api')->login($this->super))->json($method, '/api/admin/calculation'.$url, $data);
    }

    private function order(string $code, string $project, string $customer = 'QA CUSTOMER', string $confirmed = '2026-10-15'): Order
    {
        $o = new Order;
        $o->forceFill(['code' => $code, 'customer' => $customer, 'project' => $project, 'confirmed' => $confirmed, 'sft' => 100, 'rate' => 1000, 'tax' => 18,
            'written_off' => 'No', 'statuses' => ['comm' => 'YET TO SHARE']])->save();

        return $o;
    }

    public function test_analytics_projects_are_listed_and_a_new_one_appears_at_once(): void
    {
        $this->order('PV-2610-001', 'LAKE VIEW VILLA');
        $rows = collect($this->api('GET', '/analytics-projects')->assertOk()->json('data'));
        $this->assertSame(['PV-2610-001'], $rows->pluck('code')->all());
        $this->assertSame(['order_id', 'code', 'customer', 'project', 'confirmed', 'start_month', 'status', 'calc_project_id'], array_keys($rows[0]));
        $this->assertSame('2026-10', $rows[0]['start_month']);
        $this->assertNull($rows[0]['calc_project_id']);

        // A project created in Customer & Orders / Analytics is offered straight away (newest first).
        $this->order('PV-2612-001', 'NEW TOWER', 'QA BUILDERS', '2026-12-01');
        $this->assertSame(['PV-2612-001', 'PV-2610-001'], collect($this->api('GET', '/analytics-projects')->json('data'))->pluck('code')->all());
    }

    public function test_starting_a_calculation_links_it_to_the_analytics_project(): void
    {
        $o = $this->order('PV-2610-001', 'LAKE VIEW VILLA');
        $r = $this->api('POST', '/projects', ['order_code' => 'PV-2610-001'])->assertCreated();
        $id = $r->json('data.id');
        $r->assertJsonPath('data.name', 'LAKE VIEW VILLA')->assertJsonPath('data.reference', 'PV-2610-001')->assertJsonPath('data.start_month', '2026-10')
            ->assertJsonPath('data.order.code', 'PV-2610-001')->assertJsonPath('data.order.customer', 'QA CUSTOMER');
        $this->assertSame($o->id, CalcProject::find($id)->order_id);
        $this->assertSame($id, collect($this->api('GET', '/analytics-projects')->json('data'))->firstWhere('code', 'PV-2610-001')['calc_project_id']);
        // Its monthly calculation works as before.
        $this->api('POST', "/projects/$id/months", ['month' => '2026-10'])->assertCreated();
        $this->assertSame(1, CalcMonth::where('project_id', $id)->count());
        $this->assertSame('project_created', CalcAudit::where('project_id', $id)->value('action'));
        // The start month always follows Analytics (the confirmed month), whatever is sent.
        $this->order('PV-2610-002', 'HILL HOUSE');
        $this->api('POST', '/projects', ['order_code' => 'PV-2610-002', 'start_month' => '2026-11'])->assertCreated()->assertJsonPath('data.start_month', '2026-10');
    }

    public function test_the_same_analytics_project_cannot_get_a_second_calculation(): void
    {
        $o = $this->order('PV-2610-001', 'LAKE VIEW VILLA');
        $id = $this->api('POST', '/projects', ['order_code' => 'PV-2610-001'])->assertCreated()->json('data.id');
        $this->api('POST', '/projects', ['order_code' => 'PV-2610-001'])->assertStatus(409)->assertJsonPath('project_id', $id);
        $this->assertSame(1, CalcProject::where('order_id', $o->id)->count());
        // Database guard as well.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $p = new CalcProject(['name' => 'X', 'start_month' => '2026-10']);
        $p->order_id = $o->id;
        $p->save();
    }

    public function test_manual_project_creation_is_no_longer_possible(): void
    {
        $this->api('POST', '/projects', ['name' => 'Typed Project', 'start_month' => '2026-11'])->assertStatus(422)->assertJsonValidationErrors('order_code');
        $this->api('POST', '/projects', ['order_code' => 'PV-9999-999'])->assertStatus(422)->assertJsonValidationErrors('order_code');
        $this->assertSame(0, CalcProject::count());
    }

    public function test_a_linked_project_shows_the_current_analytics_name_and_only_notes_change_here(): void
    {
        $o = $this->order('PV-2610-001', 'LAKE VIEW VILLA');
        $id = $this->api('POST', '/projects', ['order_code' => 'PV-2610-001'])->json('data.id');
        $o->forceFill(['project' => 'LAKE VIEW VILLA PHASE 2'])->save(); // renamed in Customer & Orders
        $this->assertSame('LAKE VIEW VILLA PHASE 2', collect($this->api('GET', '/projects')->json('data'))->firstWhere('id', $id)['name']);
        $r = $this->api('PUT', "/projects/$id", ['name' => 'Something else', 'reference' => 'X', 'start_month' => '2026-09', 'notes' => 'Demo note'])->assertOk();
        $r->assertJsonPath('data.name', 'LAKE VIEW VILLA PHASE 2')->assertJsonPath('data.reference', 'PV-2610-001')->assertJsonPath('data.start_month', '2026-10')->assertJsonPath('data.notes', 'Demo note');
    }

    public function test_the_months_follow_analytics_from_the_confirmed_month_to_this_month_and_nothing_is_created_automatically(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-02 10:00', 'Asia/Kolkata'));
        $o = $this->order('PV-2610-001', 'LAKE VIEW VILLA', 'QA CUSTOMER', '2026-10-18');
        $o->forceFill(['installation_date' => '2026-11-30'])->save();
        foreach ([['2026-10-20', 270000, 'payment'], ['2026-11-18', 200000, 'payment'], ['2026-11-25', 20000, 'refund']] as $i => [$d, $amt, $kind]) {
            \App\Models\OrderManagement\OrderReceipt::create(['order_id' => $o->id, 'date' => $d, 'amount' => $amt, 'kind' => $kind, 'position' => $i]);
        }
        $id = $this->api('POST', '/projects', ['order_code' => 'PV-2610-001'])->json('data.id');
        $a = $this->api('GET', "/projects/$id")->assertOk()->json('data.analytics');
        $this->assertSame(['2026-10-18', '2026-11-30', null], [$a['confirmed'], $a['installation_date'], $a['completed_at']]);
        $this->assertSame(['2026-10', '2026-11', '2026-12'], array_column($a['months'], 'month'));
        $this->assertSame([27000000, 18000000, 0], array_column($a['months'], 'receipts')); // paise, net of the refund
        $this->assertSame([true, false, false], array_column($a['months'], 'confirmed'));
        $this->assertSame([false, true, false], array_column($a['months'], 'installation'));
        $this->assertSame(0, CalcMonth::where('project_id', $id)->count()); // nothing created automatically

        // Adding a month: only an Analytics month; before the confirmed month or after this month is refused.
        $this->api('POST', "/projects/$id/months", ['month' => '2026-09'])->assertStatus(422)->assertJsonValidationErrors('month');
        $this->api('POST', "/projects/$id/months", ['month' => '2027-01'])->assertStatus(422)->assertJsonValidationErrors('month');
        $mid = $this->api('POST', "/projects/$id/months", ['month' => '2026-11'])->assertCreated()->json('data.id');
        $m = CalcMonth::find($mid);
        $this->assertSame(['draft', null, null], [$m->status, $m->received_paise, $m->sft_centi]); // an empty draft: figures are entered by the user
        $months = collect($this->api('GET', "/projects/$id")->json('data.analytics.months'))->keyBy('month');
        $this->assertSame($mid, $months['2026-11']['month_id']);
        $this->assertNull($months['2026-10']['month_id']);
    }

    public function test_calculation_shows_only_analytics_projects_and_has_no_manual_linking(): void
    {
        // A calculation project not linked to Analytics (as an independent project would be) is never listed,
        // opened or changed, and there is no endpoint to link one by hand (2026-12-02).
        $this->order('PV-2611-001', 'ABZ HOMES');
        $linked = $this->api('POST', '/projects', ['order_code' => 'PV-2611-001'])->assertCreated()->json('data.id');
        $loose = CalcProject::create(['name' => 'Independent', 'reference' => '12345', 'start_month' => '2026-11']);
        $this->assertSame([$linked], collect($this->api('GET', '/projects')->assertOk()->json('data'))->pluck('id')->all());
        $this->api('GET', "/projects/{$loose->id}")->assertNotFound();
        $this->api('PUT', "/projects/{$loose->id}", ['notes' => 'x'])->assertNotFound();
        $this->api('POST', "/projects/{$loose->id}/months", ['month' => '2026-11'])->assertNotFound();
        $this->api('POST', "/projects/{$loose->id}/link", ['order_code' => 'PV-2611-001'])->assertNotFound();
        $this->assertSame(0, CalcMonth::where('project_id', $loose->id)->count());
    }

    public function test_migration_links_only_unambiguous_matches(): void
    {
        $byCode = CalcProject::create(['name' => 'Anything', 'reference' => 'PV-2610-010', 'start_month' => '2026-10']);
        $byName = CalcProject::create(['name' => 'Hill  house', 'start_month' => '2026-10']);
        $ambiguous = CalcProject::create(['name' => 'Twin Tower', 'start_month' => '2026-10']);
        $none = CalcProject::create(['name' => 'ABZ', 'reference' => '12345', 'start_month' => '2026-11']);
        $a = $this->order('PV-2610-010', 'SOMETHING');
        $b = $this->order('PV-2610-011', 'HILL HOUSE');
        $this->order('PV-2610-012', 'TWIN TOWER'); $this->order('PV-2610-013', 'TWIN TOWER');
        DB::table('calc_projects')->update(['order_id' => null]);
        $migration = require database_path('migrations/2026_12_02_000002_link_calc_projects_to_orders.php');
        $migration->down();
        $migration->up();
        $this->assertSame([$a->id, $b->id, null, null], [$byCode->fresh()->order_id, $byName->fresh()->order_id, $ambiguous->fresh()->order_id, $none->fresh()->order_id]);
        $this->assertSame(4, CalcProject::count());
    }

    public function test_deleting_the_analytics_project_keeps_the_calculation(): void
    {
        $o = $this->order('PV-2610-001', 'LAKE VIEW VILLA');
        $id = $this->api('POST', '/projects', ['order_code' => 'PV-2610-001'])->json('data.id');
        $this->api('POST', "/projects/$id/months", ['month' => '2026-10'])->assertCreated();
        $o->delete();
        $p = CalcProject::find($id);
        $this->assertNotNull($p);
        $this->assertNull($p->order_id);
        $this->assertSame('LAKE VIEW VILLA', $p->displayName());
        $this->assertSame(1, CalcMonth::where('project_id', $id)->count());
        // Kept in the database, but Calculation shows Analytics projects only.
        $this->assertSame([], $this->api('GET', '/projects')->json('data'));
    }
}
