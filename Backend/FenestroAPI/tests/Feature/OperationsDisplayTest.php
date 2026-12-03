<?php

namespace Tests\Feature;

use App\Models\ActionHub\Action;
use App\Models\OrderManagement\InventoryProfile;
use App\Models\OrderManagement\Order;
use App\Models\User;
use App\Support\LeadWorkflow;
use App\Support\OpsDisplayAccess;
use App\Support\OrderManagement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Operations Dashboard TV (GET /api/display/operations): display key only, read-only, CNS classification, no sensitive data. */
class OperationsDisplayTest extends TestCase
{
    use RefreshDatabase;

    private string $key;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'Asia/Kolkata')->utc());
        $this->key = 'Factory-TV-Key-2026';
        OpsDisplayAccess::set($this->key, 'Test admin');
        foreach (['ops-display:127.0.0.1', 'ops-display-signin:127.0.0.1', 'ops-display-signin-hour:127.0.0.1'] as $k) {
            RateLimiter::clear($k);
        }
        $this->admin = User::create(['name' => 'Admin Person', 'email' => 'admin@example.test', 'phone' => '9000000001', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
    }

    /** Sign a TV in with the key; returns the session token, or the refusal response. */
    private function signIn(string $key)
    {
        $r = $this->withHeaders(['Authorization' => ''])->postJson('/api/display/session', ['key' => $key]);

        return $r->status() === 201 ? $r->json('session') : $r;
    }

    private function withTvSession(?string $token, string $method = 'GET', string $path = '/api/display/operations')
    {
        return $this->withHeaders(['Authorization' => '', 'X-Display-Session' => (string) $token])->json($method, $path);
    }

    /** As the TV does it: sign in with the key, then read the data with the session (a refused sign-in is returned as is). */
    private function display(?string $key = 'default')
    {
        $key = $key === 'default' ? $this->key : $key;
        if ($key === null) {
            return $this->withTvSession(null);
        }
        $s = $this->signIn($key);

        return is_string($s) ? $this->withTvSession($s) : $s;
    }

    private function cns(): array
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');

        return $this->withToken(JWTAuth::fromUser($this->admin))->getJson('/api/admin/order-management/cns-dashboard')->assertOk()->json('data');
    }

    private function seedRecords(): void
    {
        $done = [];
        foreach (OrderManagement::statuses() as $key => $s) {
            $done[$key] = $key === 'comm' ? 'QSHARE' : $s['done'][0];
        }
        $mk = fn (string $code, array $st, ?string $ago) => Order::create([
            'code' => $code, 'customer' => "Customer {$code}", 'project' => "Project {$code}", 'phone' => '9876500001', 'email' => "c{$code}@example.test",
            'confirmed' => '2026-10-01', 'sft' => 100, 'rate' => 100, 'tax' => 18, 'written_off' => false, 'statuses' => array_merge($done, $st),
            'last_comm_change' => $ago ? now()->sub($ago) : null, 'updated_by' => $this->admin->id,
        ]);
        $mk('PV-2611-001', ['comm' => 'YET TO SHARE'], null);                                // red, never shared
        $mk('PV-2611-002', ['profile' => 'YET TO ORDER'], '6 days');                         // red, overdue since 2 days
        $mk('PV-2611-003', ['profile' => 'YET TO ORDER', 'docs' => 'YET TO SHARE'], '1 day'); // orange
        $mk('PV-2611-004', [], '1 day');                                                     // green

        $act = fn (string $type, string $status, string $when) => Action::create(['customer' => 'Cust', 'project' => 'Proj', 'phone' => '9876543210', 'description' => "{$type} {$status}",
            'action_type' => $type, 'scheduled_at' => CarbonImmutable::parse($when, 'Asia/Kolkata')->utc(), 'status' => $status, 'assigned_to' => 'Arif', 'version' => 1, 'status_changed_at' => now()]);
        $act('Snag', 'Delayed', '2026-11-09 15:00');
        $act('Installation', 'Get Ready', '2026-11-10 16:30');
        $act('Task', 'On Track', '2026-11-20 10:00');

        $a = InventoryProfile::create(['code' => 'A1', 'item' => 'Frame', 'unit' => 'NOS', 'base_stock' => 2, 'stock' => 2, 'unit_cost' => 100]);
        $a->usages()->create(['usage_key' => 'PV-2611-003', 'qty' => 5]);
        InventoryProfile::create(['code' => 'B2', 'item' => 'Sash', 'unit' => 'NOS', 'base_stock' => 0, 'stock' => 0, 'unit_cost' => 50]);
        InventoryProfile::create(['code' => 'C3', 'item' => 'Glass', 'unit' => 'NOS', 'base_stock' => 10, 'stock' => 10, 'unit_cost' => 50]);

        $l = LeadWorkflow::create(['client_name' => 'Lead Person', 'client_phone' => '9123400031', 'type' => 'B2C', 'assigned_to' => 'Arif'], $this->admin);
        $l->forceFill(['status_code' => LeadWorkflow::RECEIVED])->save(); // red: not contacted yet
        $s = LeadWorkflow::create(['client_name' => 'Soon Person', 'client_phone' => '9123400032', 'type' => 'B2C', 'assigned_to' => 'Ashu'], $this->admin);
        $s->forceFill(['status_code' => 'MSRMT-SCH', 'scheduled_at' => CarbonImmutable::parse('2026-11-11 15:00', 'Asia/Kolkata')->utc()])->save(); // amber
    }

    public function test_no_active_key_means_no_access(): void
    {
        $this->display()->assertOk();
        OpsDisplayAccess::revokeActive('revoked_by_admin', 'Test');
        $this->display()->assertUnauthorized();
        $this->display('')->assertUnauthorized();
    }

    public function test_changing_the_key_takes_effect_on_the_next_request(): void
    {
        $this->display()->assertOk();
        OpsDisplayAccess::set('Second-Key-ABC', 'Test');
        $this->display()->assertUnauthorized();
        $this->display('Second-Key-ABC')->assertOk();
    }

    public function test_a_signed_in_tv_keeps_only_a_session_which_ends_when_the_key_changes_or_is_revoked(): void
    {
        $s = $this->signIn($this->key);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $s);
        $this->assertNotSame($this->key, $s);
        $this->assertSame(hash('sha256', $s), DB::table('ops_display_sessions')->value('token_hash')); // only the hash is stored
        $this->withTvSession($s)->assertOk();
        $this->withTvSession($s, 'GET', '/api/display/session')->assertOk();

        OpsDisplayAccess::set('Rotated-Key-777', 'Test');                 // key changed → the old session is over
        $this->withTvSession($s)->assertUnauthorized();
        $s2 = $this->signIn('Rotated-Key-777');
        $this->withTvSession($s2)->assertOk();
        OpsDisplayAccess::revokeActive('revoked_by_admin', 'Test');       // revoked → every session is over
        $this->withTvSession($s2)->assertUnauthorized();
        $this->withTvSession($s2, 'GET', '/api/display/session')->assertUnauthorized();
        $this->assertSame(0, DB::table('ops_display_sessions')->count());
    }

    public function test_sign_out_and_idle_sessions_end(): void
    {
        $s = $this->signIn($this->key);
        $this->withTvSession($s, 'DELETE', '/api/display/session')->assertOk();
        $this->withTvSession($s)->assertUnauthorized();
        $old = $this->signIn($this->key);
        $this->travel(OpsDisplayAccess::SESSION_IDLE_MINUTES + 1)->minutes();
        $this->withTvSession($old)->assertUnauthorized();
    }

    public function test_the_raw_key_admin_tokens_and_partner_codes_never_open_the_data(): void
    {
        $this->withHeaders(['X-Display-Key' => $this->key])->getJson('/api/display/operations')->assertUnauthorized();   // old raw-key header
        $this->withHeaders(['X-Display-Session' => $this->key])->getJson('/api/display/operations')->assertUnauthorized(); // key is not a session
        $this->withToken(JWTAuth::fromUser($this->admin))->getJson('/api/display/operations')->assertUnauthorized();      // admin login
        $partner = User::create(['name' => 'Partner', 'phone' => '9000000002', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->app['auth']->forgetGuards();
        $this->withToken(JWTAuth::fromUser($partner))->getJson('/api/display/operations')->assertUnauthorized();          // partner login
        $code = \App\Support\PartnerCommonCode::enabled() ? \App\Support\PartnerCommonCode::set(null, 'Test')['code'] : '482913';
        $this->signIn($code)->assertUnauthorized();                                                                         // partner access code
        $this->withToken(JWTAuth::fromUser($this->admin))->postJson('/api/display/session', ['key' => ''])->assertUnauthorized();
    }

    public function test_missing_or_wrong_key_is_refused_and_an_admin_token_alone_does_not_open_it(): void
    {
        $this->display(null)->assertUnauthorized();
        $this->display('wrong-'.$this->key)->assertUnauthorized();
        $this->withToken(JWTAuth::fromUser($this->admin))->getJson('/api/display/operations')->assertUnauthorized();
        $this->assertStringNotContainsString($this->key, $this->display('nope')->getContent());
        $this->display()->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_same_red_orange_classification_as_the_cns_dashboard_and_source_modules(): void
    {
        $this->seedRecords();
        $tv = $this->display()->assertOk()->json('data');
        $cns = $this->cns();

        // Slide 1: every active project as a row; its colour is the CNS Dashboard's classification.
        $rows = collect($tv['readiness']['rows'])->keyBy('id');
        $this->assertSame(['PV-2611-001' => 'red', 'PV-2611-002' => 'red', 'PV-2611-003' => 'orange', 'PV-2611-004' => 'green'], $rows->map->tone->sortKeys()->all());
        $this->assertEqualsCanonicalizing(array_column($cns['readiness']['red'], 'id'), $rows->where('tone', 'red')->keys()->all());
        $this->assertEqualsCanonicalizing(array_column($cns['readiness']['orange'], 'id'), $rows->where('tone', 'orange')->keys()->all());
        $this->assertSame([2, 1, 1, 4], [$tv['readiness']['red_count'], $tv['readiness']['orange_count'], $tv['readiness']['green_count'], $tv['readiness']['total']]);
        $this->assertSame(['red', 'red', 'orange', 'green'], array_column($tv['readiness']['rows'], 'tone')); // red first
        // Status headings once (the CNS columns), each project's values in the same columns.
        $this->assertSame(['comm', 'profile', 'sizeqc', 'glass', 'prodHardware', 'installHardware', 'docs', 'exceptions'], array_column($tv['readiness']['columns'], 'key'));
        $this->assertSame('PROJ STATUS COMM', $tv['readiness']['columns'][0]['label']);
        $p3 = $rows['PV-2611-003']['cells'];
        $this->assertSame([true, false, false, true], [$p3['comm']['done'], $p3['profile']['done'], $p3['docs']['done'], $p3['glass']['done']]); // fresh comm green; pending red
        $this->assertSame(['YET TO ORDER', 'YET TO SHARE'], [$p3['profile']['value'], $p3['docs']['value']]);
        $this->assertFalse($rows['PV-2611-002']['cells']['comm']['done']);   // 4 days passed → red
        $this->assertSame('YET TO SHARE', $rows['PV-2611-001']['cells']['comm']['value']);
        // Stock alert: A1 is at −3 and used by PV-2611-003.
        $this->assertEquals([['code' => 'A1', 'current_stock' => -3]], $rows['PV-2611-003']['stock_alerts']);
        $this->assertSame([], $rows['PV-2611-004']['stock_alerts']);

        // Slide 2: every open action; Delayed = red, Get Ready = orange, On Track = green; KPIs per existing type.
        $this->assertSame(['Snag', 'Service', 'Task', 'Installation', 'Other'], array_column($tv['action_hub']['types'], 'key'));
        $items = collect($tv['action_hub']['items']);
        $this->assertSame([['Snag', 'Delayed', 'red'], ['Installation', 'Get Ready', 'orange'], ['Task', 'On Track', 'green']],
            $items->map(fn ($i) => [$i['type_key'], $i['status'], $i['tone']])->all());
        $this->assertSame(['09 Nov 2026', '03:00 PM', 'Arif', 'Snag Delayed', 'PROJ'], [$items[0]['date'], $items[0]['time'], $items[0]['assigned_to'], $items[0]['activity'], $items[0]['project']]);
        $this->assertMatchesRegularExpression('/^\+91 \d{2}••••••\d{2}$/', $items[0]['phone']);   // partly masked on the public screen
        $kpi = collect($tv['action_hub']['types'])->keyBy('key');
        $this->assertSame([1, 0, 0], [$kpi['Snag']['red_count'], $kpi['Snag']['orange_count'], $kpi['Snag']['green_count']]);
        $this->assertSame([0, 0, 1], [$kpi['Task']['red_count'], $kpi['Task']['orange_count'], $kpi['Task']['green_count']]);
        $this->assertSame([1, 1, 1], [$tv['action_hub']['red_count'], $tv['action_hub']['orange_count'], $tv['action_hub']['green_count']]);
        $this->assertSame([$cns['action_hub']['red_count'], $cns['action_hub']['orange_count']], [$tv['action_hub']['red_count'], $tv['action_hub']['orange_count']]);

        // Slide 3: PV-2611-003 needs 5 of A1 (stock 2 → current −3: shortage 3); B2 at zero with no requirement; C3 not listed.
        $this->assertEquals([['id' => 'PV-2611-003', 'customer' => 'CUSTOMER PV-2611-003', 'project' => 'PROJECT PV-2611-003', 'items' => [['code' => 'A1', 'item' => 'Frame', 'unit' => 'NOS', 'qty' => 5.0, 'status' => 'shortage']]]],
            $tv['inventory']['projects']);
        $stock = collect($tv['inventory']['stock'])->keyBy('code');
        $this->assertSame(['A1', 'B2'], $stock->keys()->all());
        $this->assertEquals([-3, 5, 2, 3, 'shortage'], [$stock['A1']['current_stock'], $stock['A1']['required'], $stock['A1']['available'], $stock['A1']['shortage'], $stock['A1']['status']]);
        $this->assertEquals([0, 0, 0, 0, 'zero', []], [$stock['B2']['current_stock'], $stock['B2']['required'], $stock['B2']['available'], $stock['B2']['shortage'], $stock['B2']['status'], $stock['B2']['projects']]);
        $this->assertSame([1, 1, 2], [$tv['inventory']['shortage_count'], $tv['inventory']['zero_count'], $tv['inventory']['material_count']]);
        $this->assertArrayNotHasKey('leads', $tv); // the Opportunity Progress Monitor is no longer on the TV
    }

    public function test_no_money_contact_details_or_admin_names_are_sent(): void
    {
        $this->seedRecords();
        $res = $this->display()->assertOk();
        $data = $res->json('data');
        $this->assertSame(['generated_at', 'readiness', 'action_hub', 'inventory'], array_keys($data));
        $body = json_encode($data, JSON_UNESCAPED_UNICODE);
        $phones = Action::pluck('phone')->merge(Order::pluck('phone'))->merge(User::pluck('phone'))->filter()->unique();
        foreach ($phones as $phone) {
            $this->assertStringNotContainsString($phone, $body, 'a full phone number is on the TV');
        }
        foreach (['@example.test', 'Admin Person', 'outstanding', 'invoice', 'receivables', 'unit_cost', '"email"', 'updated_by', 'Lead Person'] as $secret) {
            $this->assertStringNotContainsString($secret, $body, "TV response contains {$secret}");
        }
    }

    public function test_read_only_and_get_only(): void
    {
        $this->seedRecords();
        $before = [Order::count(), InventoryProfile::sum('base_stock'), Action::orderBy('id')->pluck('status')->all()];
        $this->display()->assertOk();
        $this->display()->assertOk();
        $this->assertSame($before, [Order::count(), InventoryProfile::sum('base_stock'), Action::orderBy('id')->pluck('status')->all()]);
        $s = $this->signIn($this->key);
        $this->withTvSession($s, 'POST')->assertStatus(405);
        $this->withTvSession($s, 'DELETE')->assertStatus(405);
    }

    public function test_key_guessing_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->signIn('guess-key-'.$i)->assertUnauthorized();
        }
        $this->signIn('guess-key-11')->assertStatus(429);
        $this->signIn($this->key)->assertStatus(429); // the limit applies per IP whatever the key
    }

    public function test_inventory_requirements_reconcile_with_the_inventory_module_without_double_counting(): void
    {
        $base = ['confirmed' => '2026-10-01', 'sft' => 100, 'rate' => 100, 'tax' => 18, 'written_off' => 'No', 'last_comm_change' => now()->subDay()];
        $mk = fn (string $code, string $comm) => Order::create($base + ['code' => $code, 'customer' => "C {$code}", 'project' => "P {$code}", 'statuses' => OrderManagement::normaliseStatuses(['comm' => $comm])]);
        $mk('PV-2611-011', 'QSHARE');
        $mk('PV-2611-012', 'ADV RCVD');
        $mk('PV-2611-013', 'PROJECT COMPLETED'); // completed: its usage is consumed stock, not a requirement
        $shared = InventoryProfile::create(['code' => 'S1', 'item' => 'Shared sash', 'unit' => 'LEN', 'base_stock' => 10, 'stock' => 10, 'unit_cost' => 1]);
        foreach (['PV-2611-011' => 4, 'PV-2611-012' => 5, 'PV-2611-013' => 3] as $code => $qty) {
            $shared->usages()->create(['usage_key' => $code, 'qty' => $qty]);
        }
        $exact = InventoryProfile::create(['code' => 'E1', 'item' => 'Exact bead', 'unit' => 'LEN', 'base_stock' => 6, 'stock' => 6, 'unit_cost' => 1]);
        $exact->usages()->create(['usage_key' => 'PV-2611-011', 'qty' => 6]);
        InventoryProfile::create(['code' => 'K1', 'item' => 'Spare stock', 'unit' => 'LEN', 'base_stock' => 50, 'stock' => 50, 'unit_cost' => 1]);

        $inv = $this->display()->assertOk()->json('data.inventory');
        $stock = collect($inv['stock'])->keyBy('code');
        // S1: current = 10 − (4 + 5 + 3) = −2 (Inventory module); required by the ACTIVE projects = 9 (each project once).
        $s1 = InventoryProfile::with('usages')->where('code', 'S1')->first();
        $this->assertEquals($s1->currentStock(), $stock['S1']['current_stock']);
        $this->assertEquals([-2, 9, 7, 2, 'shortage'], [$stock['S1']['current_stock'], $stock['S1']['required'], $stock['S1']['available'], $stock['S1']['shortage'], $stock['S1']['status']]);
        $this->assertEquals([['id' => 'PV-2611-011', 'customer' => 'C PV-2611-011', 'qty' => 4], ['id' => 'PV-2611-012', 'customer' => 'C PV-2611-012', 'qty' => 5]], $stock['S1']['projects']);
        // E1: exactly enough — zero left, no shortage.
        $this->assertEquals([0, 6, 6, 0, 'zero'], [$stock['E1']['current_stock'], $stock['E1']['required'], $stock['E1']['available'], $stock['E1']['shortage'], $stock['E1']['status']]);
        $this->assertArrayNotHasKey('K1', $stock->all()); // in stock and not required: not a requirement
        $projects = collect($inv['projects'])->keyBy('id');
        $this->assertSame(['PV-2611-011', 'PV-2611-012'], $projects->keys()->all()); // the completed project is not listed
        $this->assertEquals([['S1', 4], ['E1', 6]], collect($projects['PV-2611-011']['items'])->sortBy('code')->map(fn ($i) => [$i['code'], $i['qty']])->sortByDesc(0)->values()->all());
    }

}
