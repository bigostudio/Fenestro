<?php

namespace Tests\Feature;

use App\Models\ActionHub\Action;
use App\Models\Lead;
use App\Models\OrderManagement\InventoryProfile;
use App\Models\OrderManagement\Order;
use App\Models\User;
use App\Support\LeadWorkflow;
use App\Support\OrderManagement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** CNS Dashboard: red / orange counts use each source module's own rules, once per record, admin only. */
class CnsDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 10 Nov 2026, 10:00 IST.
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'Asia/Kolkata')->utc());
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'phone' => '9000000001', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
    }

    private function api(string $url, ?User $as = null)
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');

        return $this->withToken(JWTAuth::fromUser($as ?? $this->admin))->getJson('/api/admin'.$url);
    }

    /** All readiness statuses done, then the overrides. */
    private function order(string $code, array $statuses, ?string $commChangedAgo, float $paid, float $sft = 100): Order
    {
        $done = [];
        foreach (OrderManagement::statuses() as $key => $s) {
            $done[$key] = $key === 'comm' ? 'QSHARE' : $s['done'][0];
        }
        $o = Order::create([
            'code' => $code, 'customer' => "Customer {$code}", 'project' => "Project {$code}", 'confirmed' => '2026-10-01',
            'sft' => $sft, 'rate' => 100, 'tax' => 0, 'written_off' => false, 'statuses' => array_merge($done, $statuses),
            'last_comm_change' => $commChangedAgo ? now()->sub($commChangedAgo) : null,
            'completed_at' => isset($statuses['comm']) && OrderManagement::isCompletionValue($statuses['comm']) ? now() : null,
        ]);
        if ($paid > 0) {
            $o->receipts()->create(['date' => '2026-10-02', 'amount' => $paid, 'kind' => 'payment', 'position' => 0]);
        }

        return $o;
    }

    private function action(string $type, string $status, string $when): Action
    {
        static $n = 0;
        $n++;

        return Action::create(['customer' => "Cust {$n}", 'project' => "Proj {$n}", 'phone' => '9876543210', 'description' => "{$type} item {$n}", 'action_type' => $type,
            'action_other' => $type === 'Other' ? 'Site visit' : null, 'scheduled_at' => CarbonImmutable::parse($when, 'Asia/Kolkata')->utc(), 'status' => $status,
            'assigned_to' => 'Arif', 'version' => 1, 'status_changed_at' => now()]);
    }

    public function test_counts_and_lists_follow_each_modules_rules_without_double_counting(): void
    {
        // Production Readiness (invoice 10,000 each).
        $this->order('PV-2611-001', ['comm' => 'YET TO SHARE'], null, 0);                      // red: nothing shared
        $this->order('PV-2611-002', [], '5 days', 4000);                                       // red: 4 days passed (all else done)
        $this->order('PV-2611-003', ['profile' => 'YET TO ORDER', 'docs' => 'YET TO SHARE'], '1 day', 2000); // orange: comm green, 2 pending
        $this->order('PV-2611-004', [], '1 day', 10000);                                       // green: nothing to act on, fully paid
        $this->order('PV-2611-005', ['comm' => 'PROJECT COMPLETED'], '9 days', 6000);          // completed, money due → Receivables red only
        $this->order('PV-2611-006', ['comm' => 'PROJECT COMPLETED'], '9 days', 10000);         // completed & paid → archived, nowhere
        $this->order('PV-2611-007', ['comm' => 'PROJECT ABORT', 'profile' => 'YET TO ORDER'], '9 days', 3000); // aborted → nowhere

        // Action Hub: Delayed = red, Get Ready = orange (2 working days before the appointment).
        $this->action('Snag', 'Delayed', '2026-11-09 11:00');
        $this->action('Snag', 'Get Ready', '2026-11-11 11:00');
        $this->action('Task', 'Delayed', '2026-11-09 15:00');
        $this->action('Installation', 'Get Ready', '2026-11-12 11:00');
        $this->action('Other', 'Get Ready', '2026-11-11 16:00');
        $this->action('Service', 'Completed', '2026-11-02 11:00');
        $autoRed = $this->action('Service', 'On Track', '2026-11-09 09:00'); // past → refresh makes it Delayed, as Action Hub would

        // Inventory: stock ≤ 0 = red; also needed by a project = shortage.
        $short = InventoryProfile::create(['code' => 'A1', 'item' => 'Frame', 'unit' => 'NOS', 'base_stock' => 2, 'stock' => 2, 'unit_cost' => 100]);
        $short->usages()->create(['usage_key' => 'PV-2611-003', 'qty' => 5]);
        InventoryProfile::create(['code' => 'B2', 'item' => 'Sash', 'unit' => 'NOS', 'base_stock' => 0, 'stock' => 0, 'unit_cost' => 50]);
        InventoryProfile::create(['code' => 'C3', 'item' => 'Glass', 'unit' => 'NOS', 'base_stock' => 10, 'stock' => 10, 'unit_cost' => 50]);

        $d = $this->api('/order-management/cns-dashboard')->assertOk()->json('data');

        // A. Readiness: each active project once, in at most one list.
        $this->assertSame(['PV-2611-002', 'PV-2611-001'], array_column($d['readiness']['red'], 'id'));
        $this->assertSame(['PV-2611-003'], array_column($d['readiness']['orange'], 'id'));
        $this->assertSame([2, 1], [$d['readiness']['red_count'], $d['readiness']['orange_count']]);
        $this->assertSame('YET TO SHARE', $d['readiness']['red'][1]['comm_status']);
        $this->assertSame('Not shared yet', $d['readiness']['red'][1]['comm_reason']);
        $this->assertStringContainsString('4 days passed', $d['readiness']['red'][0]['comm_reason']);
        $this->assertSame(['PROFILE AVAILABLE', 'PRODUCTION DOC SHARED'], array_column($d['readiness']['orange'][0]['pending'], 'label'));
        $this->assertSame(0, $d['readiness']['red'][1]['pending_count']); // red for PROJ STATUS COMM alone; the rest is done

        // B. Receivables = the Receivables page's own rows, split by completed.
        $rcv = collect($this->api('/order-management/receivables')->assertOk()->json('data'));
        $this->assertEquals(['count' => $rcv->where('completed', true)->count(), 'outstanding' => round($rcv->where('completed', true)->sum('outstanding'), 2)], $d['receivables']['red']);
        $this->assertSame($rcv->where('completed', false)->count(), $d['receivables']['orange']['count']);
        $this->assertSame([1, 3, 4], [$d['receivables']['red']['count'], $d['receivables']['orange']['count'], $d['receivables']['total']]);
        $this->assertEquals(4000, $d['receivables']['red']['outstanding']);

        // C. Action Hub: per type, and the totals equal the Action Hub page's own status filters.
        $rows = collect($d['action_hub']['rows'])->keyBy('key');
        $this->assertSame(['Snag', 'Service', 'Task', 'Installation', 'Other'], $rows->keys()->all());
        $this->assertSame(['Snags', 'Services', 'Tasks', 'Scheduled Installation', 'Others'], $rows->pluck('label')->all());
        $counts = $rows->map(fn ($r) => [$r['red_count'], $r['orange_count']])->all();
        $this->assertSame(['Snag' => [1, 1], 'Service' => [1, 0], 'Task' => [1, 0], 'Installation' => [0, 1], 'Other' => [0, 1]], $counts);
        $this->assertSame($autoRed->id, $rows['Service']['red'][0]['id']);
        $this->assertSame('Other: Site visit', $rows['Other']['orange'][0]['type']);
        $this->assertSame(['2026-11-12T11:00', 'Arif', 'Get Ready'], [$rows['Installation']['orange'][0]['due'], $rows['Installation']['orange'][0]['assigned_to'], $rows['Installation']['orange'][0]['status']]);
        $hubDelayed = count($this->api('/action-hub/actions?status=Delayed')->assertOk()->json('data'));
        $hubReady = count($this->api('/action-hub/actions?status=Get+Ready')->assertOk()->json('data'));
        $this->assertSame([$hubDelayed, $hubReady], [$d['action_hub']['red_count'], $d['action_hub']['orange_count']]);
        $this->assertSame([3, 3], [$d['action_hub']['red_count'], $d['action_hub']['orange_count']]);
        $ids = $rows->flatMap(fn ($r) => array_merge(array_column($r['red'], 'id'), array_column($r['orange'], 'id')));
        $this->assertSame($ids->count(), $ids->unique()->count(), 'an action counted twice');

        // D. Inventory.
        $this->assertSame(['A1', 'B2'], array_column($d['inventory']['red'], 'code'));
        $this->assertSame(['A1'], array_column($d['inventory']['shortage'], 'code'));
        $this->assertEquals(-3, $d['inventory']['shortage'][0]['current_stock']);
        $this->assertSame([2, 1, 3], [$d['inventory']['red_count'], $d['inventory']['shortage_count'], $d['inventory']['profiles']]);

        // Read-only: nothing about orders, receipts or inventory changed.
        $this->assertSame(7, Order::count());
        $this->assertEquals(2, InventoryProfile::where('code', 'A1')->first()->base_stock);
    }

    /** A lead as Fenestro Leads stores it, then moved to a status (and dates) directly. */
    private function lead(string $name, string $code, array $fields = [], ?User $partner = null): Lead
    {
        $l = LeadWorkflow::create(['client_name' => $name, 'client_phone' => '9123400031', 'type' => 'B2C', 'assigned_to' => 'Arif', 'referral_partner_id' => $partner?->id], $this->admin);
        $l->forceFill(array_merge(['status_code' => $code], $fields))->save();

        return $l->fresh();
    }

    public function test_opportunity_progress_monitor_uses_fenestro_leads_records_and_colour_rules(): void
    {
        $partner = User::create(['name' => 'Ravi Partner', 'phone' => '9000000003', 'role' => 'referral_partner', 'is_active' => 1]);
        $ist = fn (string $t) => CarbonImmutable::parse($t, 'Asia/Kolkata')->utc();
        $new = $this->lead('New Lead', LeadWorkflow::RECEIVED, [], $partner);                              // red: not contacted yet
        $att = $this->lead('Attempt', 'ATT-1-NP');                                                          // red: attempts
        $over = $this->lead('Overdue', 'MSRMT-SCH', ['scheduled_at' => $ist('2026-11-09 10:00')]);          // red: measurement overdue
        $soon = $this->lead('Soon', 'MSRMT-SCH', ['scheduled_at' => $ist('2026-11-11 15:00')]);             // amber: Get ready
        $this->lead('Later', 'MSRMT-SCH', ['scheduled_at' => $ist('2026-11-30 10:00')]);                     // green
        $this->lead('Measured', LeadWorkflow::FULL, ['measured_at' => $ist('2026-11-09 12:00')]);            // green (quotation period)
        $quote = $this->lead('Quote late', LeadWorkflow::FULL, ['measured_at' => $ist('2026-11-02 12:00')]); // red: discuss quotation
        $this->lead('Closed', LeadWorkflow::NO_RESPONSE_CLOSE, ['lifecycle' => LeadWorkflow::CLOSED]);       // closed: not monitored
        $this->lead('Won', LeadWorkflow::WON, ['lifecycle' => LeadWorkflow::ARCHIVED]);                      // archived: not monitored

        $d = $this->api('/order-management/cns-dashboard')->assertOk()->json('data.leads');

        // The same records and colours as the Leads page's Active tab: nothing is re-classified.
        $page = collect($this->api('/leads?tab=active')->assertOk()->json('data'));
        $this->assertSame($page->count(), $d['total']);
        $this->assertEqualsCanonicalizing($page->where('rag.rag', 'red')->pluck('id')->all(), array_column($d['red'], 'id'));
        $this->assertEqualsCanonicalizing($page->where('rag.rag', 'amber')->pluck('id')->all(), array_column($d['orange'], 'id'));
        $this->assertSame([7, 4, 1, 2], [$d['total'], $d['red_count'], $d['orange_count'], $d['green_count']]);
        $this->assertEqualsCanonicalizing([$new->id, $att->id, $over->id, $quote->id], array_column($d['red'], 'id'));
        $this->assertSame([$soon->id], array_column($d['orange'], 'id'));
        $all = array_merge(array_column($d['red'], 'id'), array_column($d['orange'], 'id'));
        $this->assertSame(count($all), count(array_unique($all)), 'a lead counted twice');

        // Row details (no phone numbers).
        $r = collect($d['red'])->keyBy('id');
        $this->assertSame([$new->lead_no, 'New Lead', 'Ravi Partner', 'Arif', 'LEAD-RCVD'], [$r[$new->id]['lead_no'], $r[$new->id]['customer'], $r[$new->id]['referred_by'], $r[$new->id]['assigned_to'], $r[$new->id]['status_code']]);
        $this->assertSame(['Measurement overdue', 'Scheduled', '2026-11-09T10:00'], [$r[$over->id]['message'], $r[$over->id]['follow_up']['kind'], $r[$over->id]['follow_up']['at']]);
        $this->assertSame([LeadWorkflow::QUOTATION, 'Measured'], [$r[$quote->id]['message'], $r[$quote->id]['follow_up']['kind']]);
        $this->assertSame(['Get ready', '2026-11-11T15:00'], [$d['orange'][0]['message'], $d['orange'][0]['follow_up']['at']]);
        $this->assertNull($r[$att->id]['referred_by']);
        $this->assertStringNotContainsString('9123400031', json_encode($d));

        // A change in Fenestro Leads shows on the next refresh (no copy is kept).
        $soon->forceFill(['scheduled_at' => $ist('2026-11-08 10:00')])->save();
        $d = $this->api('/order-management/cns-dashboard')->assertOk()->json('data.leads');
        $this->assertSame([5, 0], [$d['red_count'], $d['orange_count']]);
        $this->assertSame(9, Lead::count()); // read-only
    }

    public function test_admin_only(): void
    {
        $partner = User::create(['name' => 'Partner', 'phone' => '9000000002', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->api('/order-management/cns-dashboard', $partner)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->flushHeaders()->getJson('/api/admin/order-management/cns-dashboard')->assertUnauthorized();
        $this->api('/order-management/cns-dashboard')->assertOk()->assertJsonStructure(['data' => ['generated_at', 'readiness' => ['red', 'orange'], 'receivables' => ['red', 'orange'], 'action_hub' => ['rows'], 'inventory' => ['red', 'shortage'], 'leads' => ['red', 'orange', 'total']]]);
    }
}
