<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\OrderManagement\Order;
use App\Models\User;
use App\Support\OrderBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-12-02 enhancements (fictional data only):
 *  1. GST other than 18%: R-GST, Billable Base Value, Billable Total Invoice Value.
 *  2. PROFILE AVAILABLE: AWAITING DELIVERY is saved as ORDER GASKET FOR COLOR PROFILE.
 *  3. LEAD-WON leads → Lead Order in Customer & Order Record (one order per lead project).
 */
class OrderGstLeadOrderTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/admin/order-management';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create([
            'name' => 'QA Admin', 'email' => 'qa-admin@example.test', 'phone' => '9000000001',
            'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1,
        ]);
    }

    private function as(User $u): static
    {
        return $this->withToken(auth('api')->login($u));
    }

    private function order(array $o = []): array
    {
        return $o + [
            'customer' => 'QA CUSTOMER', 'project' => 'QA SITE', 'phone' => '9000000002', 'confirmed' => '2026-12-01',
            'sft' => 580, 'rate' => 1400, 'tax' => 10, 'receipts' => [], 'writtenOff' => 'No', 'remarks' => '',
            'statuses' => ['comm' => 'YET TO SHARE', 'profile' => 'YET TO ORDER', 'glass' => 'AWAITING DELIVERY'],
        ];
    }

    private function wonLead(string $name, string $phone, string $project, string $status = 'LEAD-WON'): Lead
    {
        static $n = 0;
        $n++;

        return Lead::create([
            'lead_no' => sprintf('PV-LD-2612-%03d', $n), 'client_name' => $name, 'client_phone' => $phone,
            'project_name' => $project, 'type' => 'B2C', 'status' => 'new', 'status_code' => $status,
        ]);
    }

    // ── Task 1: GST ─────────────────────────────────────────────────

    public function test_approved_10_percent_example_gives_the_exact_values(): void
    {
        $b = OrderBilling::forOrder(580, 1400, 10);
        $this->assertSame([
            'orderValue' => '812000.0000', 'gstRate' => '10.0000', 'rGst' => '81200.0000',
            'billableBase' => '451111.1111', 'billableTotal' => '532311.1111',
        ], $b);
    }

    public function test_18_percent_keeps_the_existing_behaviour_and_adds_nothing(): void
    {
        $this->assertNull(OrderBilling::forOrder(580, 1400, 18));
        $this->assertNull(OrderBilling::forOrder(580, 1400, 18.0));
        $this->assertNull(OrderBilling::forOrder(580, 1400, '18.00'));
    }

    /** Expected values computed independently with exact fractions (Python), rounded half-up to 4 dp. */
    public function test_other_rates_and_decimal_inputs_match_independent_exact_results(): void
    {
        $cases = [
            [1250.5, 1450.25, 12, '1813537.6250', '217624.5150', '1209025.0833', '1426649.5983'],
            [333.333, 999.999, 5, '333332.6667', '16666.6333', '92592.4074', '109259.0407'],
            [100, 100, 28, '10000.0000', '2800.0000', '15555.5556', '18355.5556'],
            [12345.678, 2345.678, 17.99, '28958985.2797', '5209721.4518', '28942896.9545', '34152618.4063'],
            [580, 1400, 0, '812000.0000', '0.0000', '0.0000', '0.0000'],
        ];
        foreach ($cases as [$sft, $rate, $tax, $ov, $rg, $base, $total]) {
            $b = OrderBilling::forOrder($sft, $rate, $tax);
            $this->assertSame([$ov, $rg, $base, $total], [$b['orderValue'], $b['rGst'], $b['billableBase'], $b['billableTotal']], "$sft × $rate @ $tax%");
        }
    }

    public function test_billing_is_returned_with_saved_orders_and_never_changes_stored_amounts(): void
    {
        $res = $this->as($this->admin)->postJson(self::API.'/orders', $this->order())->assertCreated();
        $this->assertSame('451111.1111', $res->json('data.billing.billableBase'));
        $this->assertSame('532311.1111', $res->json('data.billing.billableTotal'));
        $id = $res->json('data.id');

        // Stored order unchanged: SFT, rate and tax exactly as entered; invoice amount is still the existing formula.
        $o = Order::where('code', $id)->first();
        $this->assertEquals([580.0, 1400.0, 10.0], [$o->sft, $o->rate, $o->tax]);
        $this->assertEqualsWithDelta(812000 * 1.10, $o->invoiceAmount(), 0.001);

        // Edit: change to 12% → recalculated; then to 18% → no extra values. Values survive a reload (/data).
        $put = $this->as($this->admin)->putJson(self::API.'/orders/'.$id, $this->order(['tax' => 12]))->assertOk();
        $this->assertSame('97440.0000', $put->json('data.billing.rGst'));
        $data = $this->as($this->admin)->getJson(self::API.'/data')->assertOk();
        $row = collect($data->json('orders'))->firstWhere('id', $id);
        $this->assertSame('541333.3333', $row['billing']['billableBase']);
        $this->as($this->admin)->putJson(self::API.'/orders/'.$id, $this->order(['tax' => 18]))->assertOk()->assertJsonPath('data.billing', null);
    }

    // ── Task 2: PROFILE AVAILABLE ───────────────────────────────────

    public function test_awaiting_delivery_in_profile_available_is_saved_as_order_gasket(): void
    {
        $res = $this->as($this->admin)->postJson(self::API.'/orders', $this->order(['statuses' => [
            'profile' => 'AWAITING DELIVERY', 'glass' => 'AWAITING DELIVERY', 'prodHardware' => 'AWAITING DELIVERY', 'installHardware' => 'AWAITING DELIVERY',
        ]]))->assertCreated();
        $res->assertJsonPath('data.statuses.profile', 'ORDER GASKET FOR COLOR PROFILE')
            // Other columns keep their own values.
            ->assertJsonPath('data.statuses.glass', 'AWAITING DELIVERY')
            ->assertJsonPath('data.statuses.prodHardware', 'AWAITING DELIVERY')
            ->assertJsonPath('data.statuses.installHardware', 'AWAITING DELIVERY');
        $id = $res->json('data.id');
        $this->assertSame('ORDER GASKET FOR COLOR PROFILE', Order::where('code', $id)->first()->statuses['profile']);

        // The board sends the new value back with later edits; it is accepted and kept.
        $this->as($this->admin)->putJson(self::API.'/orders/'.$id, $this->order(['statuses' => ['profile' => 'ORDER GASKET FOR COLOR PROFILE']]))
            ->assertOk()->assertJsonPath('data.statuses.profile', 'ORDER GASKET FOR COLOR PROFILE');
        // The other options still work as before.
        foreach (['YET TO ORDER', 'AVAILABLE'] as $v) {
            $this->as($this->admin)->putJson(self::API.'/orders/'.$id, $this->order(['statuses' => ['profile' => $v]]))
                ->assertOk()->assertJsonPath('data.statuses.profile', $v);
        }
        $this->as($this->admin)->putJson(self::API.'/orders/'.$id, $this->order(['statuses' => ['profile' => 'AWAITING DELIVERY']]))
            ->assertOk()->assertJsonPath('data.statuses.profile', 'ORDER GASKET FOR COLOR PROFILE');
        $this->as($this->admin)->putJson(self::API.'/orders/'.$id, $this->order(['statuses' => ['profile' => 'SOMETHING ELSE']]))->assertStatus(422);
    }

    public function test_the_dashboard_config_sends_the_replacement_and_keeps_the_options(): void
    {
        $cfg = collect($this->as($this->admin)->getJson(self::API.'/data')->json('config.statuses'))->keyBy('key');
        $this->assertSame(['YET TO ORDER', 'AWAITING DELIVERY', 'AVAILABLE'], $cfg['profile']['options']);
        $this->assertSame(['AWAITING DELIVERY' => 'ORDER GASKET FOR COLOR PROFILE'], $cfg['profile']['replace']);
        $this->assertSame([], (array) $cfg['glass']['replace']);
        $this->assertNotContains('ORDER GASKET FOR COLOR PROFILE', $cfg['profile']['done']); // pending (red), like AWAITING DELIVERY
    }

    public function test_migration_updates_only_the_profile_value_of_existing_orders(): void
    {
        $id = $this->as($this->admin)->postJson(self::API.'/orders', $this->order(['statuses' => ['profile' => 'AVAILABLE', 'glass' => 'AWAITING DELIVERY']]))->json('data.id');
        $statuses = ['comm' => 'YET TO SHARE', 'profile' => 'AWAITING DELIVERY', 'glass' => 'AWAITING DELIVERY', 'docs' => 'SHARED'];
        DB::table('om_orders')->where('code', $id)->update(['statuses' => json_encode($statuses)]);
        $migration = require database_path('migrations/2026_12_02_000001_profile_awaiting_delivery_to_order_gasket.php');
        $migration->up();
        $after = json_decode(DB::table('om_orders')->where('code', $id)->value('statuses'), true);
        $this->assertSame(array_replace($statuses, ['profile' => 'ORDER GASKET FOR COLOR PROFILE']), $after);
    }

    // ── Task 3: Lead Order ─────────────────────────────────────────

    public function test_won_leads_are_listed_with_availability_and_customers_grouped_by_name_and_phone(): void
    {
        $v = [];
        foreach (['Villa 1', 'Villa 2', 'Villa 3', 'Villa 4'] as $p) {
            $v[$p] = $this->wonLead('John', '9000000011', $p);
        }
        $this->wonLead('john ', '+91 90000 00011', 'Villa 5');      // same customer (case, spaces, +91)
        $this->wonLead('John', '9000000099', 'Farm House');         // same name, other phone → other customer
        $this->wonLead('Mary', '9000000022', 'Tower A', 'QUOTE-SHARED'); // not won → not listed

        $rows = collect($this->as($this->admin)->getJson(self::API.'/won-leads')->assertOk()->json('data'));
        $this->assertCount(6, $rows);
        $this->assertSame(['VILLA 1', 'VILLA 2', 'VILLA 3', 'VILLA 4', 'VILLA 5'], $rows->where('customerKey', 'JOHN|9000000011')->pluck('project')->sort()->values()->all());
        $this->assertSame(['FARM HOUSE'], $rows->where('customerKey', 'JOHN|9000000099')->pluck('project')->values()->all());
        $this->assertTrue($rows->every(fn ($r) => $r['orderId'] === null));
        // Also included with the dashboard data.
        $this->assertCount(6, $this->as($this->admin)->getJson(self::API.'/data')->json('wonLeads'));
    }

    public function test_lead_order_creates_a_normal_order_linked_to_the_lead_and_removes_the_project_from_availability(): void
    {
        $villas = collect(['Villa 1', 'Villa 2', 'Villa 3', 'Villa 4'])->map(fn ($p) => $this->wonLead('John', '9000000011', $p));
        $villa2 = $villas[1];
        $before = LeadEvent::where('lead_id', $villa2->id)->count();
        $leadBefore = $villa2->fresh()->only(['client_name', 'client_phone', 'project_name', 'status_code', 'lifecycle', 'notes']);

        $res = $this->as($this->admin)->postJson(self::API.'/lead-orders', $this->order([
            'leadId' => $villa2->id, 'customer' => 'SOMEONE ELSE', 'project' => 'OTHER', 'phone' => '9000000011',
        ]))->assertCreated();
        // Customer and project come from the lead; GST values as for any order.
        $res->assertJsonPath('data.customer', 'JOHN')->assertJsonPath('data.project', 'VILLA 2')
            ->assertJsonPath('data.leadId', $villa2->id)->assertJsonPath('data.billing.billableTotal', '532311.1111');
        $code = $res->json('data.id');
        $this->assertMatchesRegularExpression('/^PV-\d{4}-\d{3}$/', $code);

        // Available projects for John: Villa 1, 3, 4 only.
        $available = collect($res->json('wonLeads'))->where('customerKey', 'JOHN|9000000011')->whereNull('orderId')->pluck('project')->sort()->values()->all();
        $this->assertSame(['VILLA 1', 'VILLA 3', 'VILLA 4'], $available);
        $this->assertSame($code, collect($res->json('wonLeads'))->firstWhere('leadId', $villa2->id)['orderId']);

        // It is a normal Customer & Orders project (appears in /data), and the lead + its history are kept.
        $this->assertSame($villa2->id, collect($this->as($this->admin)->getJson(self::API.'/data')->json('orders'))->firstWhere('id', $code)['leadId']);
        $this->assertSame($leadBefore, $villa2->fresh()->only(['client_name', 'client_phone', 'project_name', 'status_code', 'lifecycle', 'notes']));
        $this->assertSame($before + 1, LeadEvent::where('lead_id', $villa2->id)->count());
        $ev = LeadEvent::where('lead_id', $villa2->id)->latest('id')->first();
        $this->assertSame('project_linked', $ev->event);
        $this->assertSame(['from' => null, 'project' => $code, 'via' => 'Lead Order'], $ev->details);
        $this->assertSame('QA Admin', $ev->user_name);

        // Editing the order afterwards works as for any order and keeps the link.
        $this->as($this->admin)->putJson(self::API.'/orders/'.$code, $this->order(['customer' => 'JOHN', 'project' => 'VILLA 2', 'tax' => 18]))
            ->assertOk()->assertJsonPath('data.leadId', $villa2->id)->assertJsonPath('data.billing', null);
    }

    public function test_the_same_lead_can_never_get_a_second_order(): void
    {
        $lead = $this->wonLead('Asha', '9000000033', 'Plot 7');
        $first = $this->as($this->admin)->postJson(self::API.'/lead-orders', $this->order(['leadId' => $lead->id]))->assertCreated()->json('data.id');
        $this->as($this->admin)->postJson(self::API.'/lead-orders', $this->order(['leadId' => $lead->id]))
            ->assertStatus(409)->assertJsonPath('orderId', $first);
        $this->assertSame(1, Order::where('lead_id', $lead->id)->count());

        // Database guard as well: a second row with the same lead_id is refused by the unique index.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        Order::where('code', $first)->first()->replicate()->forceFill(['code' => 'PV-2612-999', 'lead_id' => $lead->id])->save();
    }

    public function test_lead_order_refuses_leads_that_are_not_won_missing_or_written_off(): void
    {
        $open = $this->wonLead('Ravi', '9000000044', 'Shop', 'QUOTE-SHARED');
        $this->as($this->admin)->postJson(self::API.'/lead-orders', $this->order(['leadId' => $open->id]))->assertStatus(422);
        $this->as($this->admin)->postJson(self::API.'/lead-orders', $this->order(['leadId' => 999999]))->assertStatus(404);
        $this->as($this->admin)->postJson(self::API.'/lead-orders', $this->order())->assertStatus(422)->assertJsonValidationErrors('leadId');
        $won = $this->wonLead('Ravi', '9000000044', 'Office');
        $this->as($this->admin)->postJson(self::API.'/lead-orders', $this->order(['leadId' => $won->id, 'writtenOff' => 'Yes']))
            ->assertStatus(422)->assertJsonValidationErrors('writtenOff');
        $this->assertSame(0, Order::count());
    }

    public function test_a_lead_without_a_project_name_uses_the_name_typed_on_the_form(): void
    {
        $lead = $this->wonLead('Kiran', '9000000055', '');
        $this->as($this->admin)->postJson(self::API.'/lead-orders', $this->order(['leadId' => $lead->id, 'project' => 'Kiran Residence']))
            ->assertCreated()->assertJsonPath('data.project', 'KIRAN RESIDENCE');
    }

    public function test_a_lead_linked_in_fenestro_leads_counts_as_converted(): void
    {
        $lead = $this->wonLead('Meena', '9000000066', 'Block C');
        $code = $this->as($this->admin)->postJson(self::API.'/orders', $this->order())->json('data.id');
        Order::where('code', $code)->update(['lead_id' => $lead->id]);
        $row = collect($this->as($this->admin)->getJson(self::API.'/won-leads')->json('data'))->firstWhere('leadId', $lead->id);
        $this->assertSame($code, $row['orderId']);
        $this->as($this->admin)->postJson(self::API.'/lead-orders', $this->order(['leadId' => $lead->id]))->assertStatus(409);
    }

    public function test_only_admins_can_list_won_leads_or_create_lead_orders(): void
    {
        $lead = $this->wonLead('Zoya', '9000000077', 'Studio');
        $this->getJson(self::API.'/won-leads')->assertStatus(401);
        $partner = User::create(['name' => 'QA Partner', 'email' => 'qa-partner@example.test', 'phone' => '9000000078', 'password' => 'Correct-Horse-9!', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->as($partner)->getJson(self::API.'/won-leads')->assertStatus(403);
        $this->as($partner)->postJson(self::API.'/lead-orders', $this->order(['leadId' => $lead->id]))->assertStatus(403);
        $this->assertSame(0, Order::count());
    }
}
