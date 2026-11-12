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
        $ids = fn (array $rows, string $k = 'id') => array_column($rows, $k);

        $this->assertSame(['PV-2611-001', 'PV-2611-002'], collect($ids($tv['readiness']['red']))->sort()->values()->all());
        $this->assertSame(['PV-2611-003'], $ids($tv['readiness']['orange']));
        $this->assertSame($ids($cns['readiness']['red']), $ids($tv['readiness']['red']));
        $this->assertSame($ids($cns['readiness']['orange']), $ids($tv['readiness']['orange']));
        $red = collect($tv['readiness']['red'])->keyBy('id');
        $this->assertNull($red['PV-2611-001']['overdue_since']);                              // never shared
        $this->assertStringStartsWith('2026-11-08', (string) $red['PV-2611-002']['overdue_since']); // 6 days ago + 4-day period
        $this->assertCount(2, $tv['readiness']['orange'][0]['pending']);
        $this->assertSame($cns['readiness']['orange'][0]['pending'], $tv['readiness']['orange'][0]['pending']);

        // Action Hub: the five existing types, Delayed = red, Get Ready = orange.
        $this->assertSame(['Snag', 'Service', 'Task', 'Installation', 'Other'], array_column($tv['action_hub']['rows'], 'key'));
        $hub = collect($tv['action_hub']['rows'])->keyBy('key');
        $this->assertSame(['Delayed'], array_column($hub['Snag']['red'], 'status'));
        $this->assertSame(['Get Ready'], array_column($hub['Installation']['orange'], 'status'));
        $this->assertSame('2026-11-09T15:00', substr($hub['Snag']['red'][0]['due'], 0, 16));
        $this->assertSame([1, 1], [$tv['action_hub']['red_count'], $tv['action_hub']['orange_count']]);
        $this->assertSame([$cns['action_hub']['red_count'], $cns['action_hub']['orange_count']], [$tv['action_hub']['red_count'], $tv['action_hub']['orange_count']]);

        // Inventory: zero / negative profiles (A1 short, B2 zero), with required quantity and the project using it.
        $inv = collect($tv['inventory']['rows'])->keyBy('code');
        $this->assertSame(['A1', 'B2'], $inv->keys()->sort()->values()->all());
        $this->assertEquals([-3, 5, true], [$inv['A1']['current_stock'], $inv['A1']['required'], $inv['A1']['shortage']]);
        $this->assertSame(['PV-2611-003', 'CUSTOMER PV-2611-003'], [$inv['A1']['projects'][0]['code'], $inv['A1']['projects'][0]['customer']]);
        $this->assertEquals([0, 0, false, []], [$inv['B2']['current_stock'], $inv['B2']['required'], $inv['B2']['shortage'], $inv['B2']['projects']]);
        $this->assertSame([$cns['inventory']['red_count'], $cns['inventory']['shortage_count']], [$tv['inventory']['zero_count'], $tv['inventory']['shortage_count']]);

        // Leads: Fenestro Leads rule.
        $this->assertSame(['Lead Person'], array_column($tv['leads']['red'], 'customer'));
        $this->assertSame(['Soon Person'], array_column($tv['leads']['orange'], 'customer'));
        $this->assertSame($ids($cns['leads']['red']), $ids($tv['leads']['red']));
    }

    public function test_no_money_contact_details_or_admin_names_are_sent(): void
    {
        $this->seedRecords();
        $res = $this->display()->assertOk();
        $data = $res->json('data');
        $this->assertSame(['generated_at', 'readiness', 'action_hub', 'inventory', 'leads'], array_keys($data));
        $body = $res->getContent();
        foreach (['9876500001', '9876543210', '9123400031', '@example.test', 'Admin Person', 'outstanding', 'invoice', 'receivables', 'unit_cost', '"phone"', '"email"', 'updated_by'] as $secret) {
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
}
