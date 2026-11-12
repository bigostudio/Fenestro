<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Measurement;
use App\Models\OrderManagement\Order;
use App\Models\PartnerCommissionPayment;
use App\Models\User;
use App\Support\LeadWorkflow;
use App\Support\OrderManagement;
use App\Support\PartnerCommission;
use App\Support\PartnerCommonCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\FakesWhatsappOtp;
use Tests\TestCase;

/**
 * Lead statuses Won (LEAD-WON) and Lost (LEAD-LOST), added 2026-11-09. Won, Lost and the aborts ("Project Abort",
 * MSRMT-ABRT-*) archive the lead; nothing is deleted. Partner outcome: lead Lost/Abort → Lost, lead Won → Won,
 * otherwise the project rules. Earned commission still needs a completed, fully paid project.
 */
class LeadOutcomeStatusTest extends TestCase
{
    use RefreshDatabase;
    use FakesWhatsappOtp;

    private const PW = 'Correct-Horse-9!';

    private User $admin;

    private User $partner;

    private string $code;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'production';
        config(['partner_access.enabled' => true]);
        $this->fakeWhatsappOtp();
        Queue::fake();
        RateLimiter::clear('partner-common-code-fail-global');
        $this->admin = User::create(['name' => 'Boss', 'email' => 'boss@example.test', 'phone' => '9123478999', 'password' => self::PW, 'role' => 'admin', 'is_active' => 1]);
        $this->partner = User::create(['name' => 'Partner One', 'phone' => '9123478001', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->code = PartnerCommonCode::set(null, 'Boss')['code'];
    }

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';
        parent::tearDown();
    }

    private function as(?string $t, string $m, string $uri, array $data = [])
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->flushHeaders();

        return $t ? $this->withToken($t)->json($m, $uri, $data) : $this->json($m, $uri, $data);
    }

    private function adminToken(): string
    {
        return $this->as(null, 'POST', '/api/admin/auth/login', ['email' => 'boss@example.test', 'password' => self::PW])->assertOk()->json('token');
    }

    private function partnerToken(): string
    {
        return $this->as(null, 'POST', '/api/auth/verify-otp', ['phone' => $this->partner->phone, 'otp' => $this->code])->assertOk()->json('token');
    }

    private function lead(string $name, float $rate = 5.0): Lead
    {
        return LeadWorkflow::create(['client_name' => $name, 'client_phone' => '90000'.random_int(10000, 99999), 'type' => 'B2C', 'referral_partner_id' => $this->partner->id, 'commission_rate' => $rate], $this->admin)->fresh();
    }

    private function order(string $code, float $sft, string $comm, float $paidShare): Order
    {
        $defaults = [];
        foreach (OrderManagement::statuses() as $k => $s) {
            $defaults[$k] = $s['default'];
        }
        $o = Order::create(['code' => $code, 'customer' => 'C '.$code, 'project' => 'P '.$code, 'phone' => '9000000999', 'confirmed' => now()->toDateString(), 'sft' => $sft, 'rate' => 1000, 'tax' => 18,
            'written_off' => 'No', 'statuses' => OrderManagement::normaliseStatuses(array_merge($defaults, ['comm' => $comm])), 'completed_at' => $comm === 'PROJECT COMPLETED' ? now() : null]);
        if ($paidShare > 0) {
            $o->receipts()->create(['date' => now()->toDateString(), 'amount' => round($o->invoiceAmount() * $paidShare, 2), 'position' => 0]);
        }

        return $o;
    }

    private function setStatus(string $t, Lead $lead, string $code, array $extra = [])
    {
        $fresh = Lead::find($lead->id);

        return $this->as($t, 'PUT', "/api/admin/leads/{$lead->id}", ['status_code' => $code, 'version' => $fresh->version] + $extra);
    }

    public function test_won_lost_and_abort_archive_the_lead_keep_everything_and_leave_the_active_tabs(): void
    {
        $t = $this->adminToken();
        $config = $this->as($t, 'GET', '/api/admin/leads/config')->json();
        $this->assertContains(['code' => 'LEAD-WON', 'label' => 'Won'], $config['statuses']);
        $this->assertContains(['code' => 'LEAD-LOST', 'label' => 'Lost'], $config['statuses']);
        $this->assertEqualsCanonicalizing(['MSRMT-ABRT-CL', 'MSRMT-ABRT-PV', 'LEAD-WON', 'LEAD-LOST'], $config['archiving_statuses']);

        $cases = ['LEAD-WON' => 'Won', 'LEAD-LOST' => 'Lost', 'MSRMT-ABRT-CL' => 'Abort - Client'];
        $leads = [];
        foreach ($cases as $code => $reason) {
            $lead = $this->lead("Case {$code}");
            Measurement::create(['lead_id' => $lead->id, 'customer_name' => $lead->client_name, 'customer_phone' => $lead->client_phone, 'type' => 'B2C', 'measured_by' => 'Ashu', 'status' => 'submitted', 'date' => now()->toDateString()]);
            $order = $this->order('PV-W-'.substr(md5($code), 0, 4), 1000, 'PROD STRTD', 0.3);
            PartnerCommission::linkOrder($lead, $order->code);
            $r = $this->setStatus($t, $lead, $code)->assertOk();
            $r->assertJsonPath('data.lifecycle', 'archived')->assertJsonPath('data.tab', 'archived')->assertJsonPath('data.closure_reason', $reason)->assertJsonPath('data.rag.rag', 'neutral');
            $fresh = Lead::find($lead->id);
            $this->assertSame($code, $fresh->status_code);
            $this->assertNotNull($fresh->measurement, 'measurement kept');
            $this->assertSame($lead->id, (int) Order::where('code', $order->code)->value('lead_id'), 'project link kept');
            $this->assertSame('PROD STRTD', Order::where('code', $order->code)->first()->statuses['comm'], 'Won/Lost never changes the project');
            $events = array_column($this->as($t, 'GET', "/api/admin/leads/{$lead->id}/history")->json('data'), 'event');
            $this->assertContains('status_changed', $events);
            $this->assertContains('archived', $events);
            $leads[$code] = $lead;
        }
        $ids = fn (string $tab) => array_column($this->as($t, 'GET', "/api/admin/leads?tab={$tab}")->json('data'), 'id');
        foreach (['active', 'new', 'in_progress', 'measured', 'closed'] as $tab) {
            foreach ($leads as $l) {
                $this->assertNotContains($l->id, $ids($tab), "archived lead shown in {$tab}");
            }
        }
        foreach ($leads as $l) {
            $this->assertContains($l->id, $ids('archived'));
        }
        $this->assertSame(3, $this->as($t, 'GET', '/api/admin/leads')->json('counts.archived'));
        $this->assertSame(3, Lead::count(), 'nothing deleted');

        // Reopening still works (any non-archiving status).
        $this->setStatus($t, $leads['LEAD-LOST'], 'ATT-1-NP')->assertOk()->assertJsonPath('data.lifecycle', 'active');
    }

    public function test_measured_tab_rule_and_measurement_statuses_are_unchanged(): void
    {
        $t = $this->adminToken();
        $full = $this->lead('Measured');
        $this->setStatus($t, $full, 'MSRMT-SCH', ['scheduled_at' => now()->addDays(3)->format('Y-m-d').'T10:00'])->assertOk();
        $this->setStatus($t, $full, 'MSRMT-FULL', ['measured_at' => now()->format('Y-m-d').'T10:00'])->assertOk()->assertJsonPath('data.tab', 'measured');
        $inc = $this->lead('Incomplete');
        $this->setStatus($t, $inc, 'MSRMT-INC', ['scheduled_at' => now()->addDays(5)->format('Y-m-d').'T10:00'])->assertOk()->assertJsonPath('data.tab', 'in_progress');
        $this->assertSame([$full->id], array_column($this->as($t, 'GET', '/api/admin/leads?tab=measured')->json('data'), 'id'));
        $this->setStatus($t, $full, 'LEAD-WON')->assertOk();
        $this->assertSame([], $this->as($t, 'GET', '/api/admin/leads?tab=measured')->json('data'), 'a Won lead leaves Measured');
    }

    public function test_partner_outcome_precedence_earned_rules_and_payments(): void
    {
        // Won + completed, fully paid project → earned.
        $won = $this->lead('Won Paid', 5);
        PartnerCommission::linkOrder($won, $this->order('PV-P-1', 2000, 'PROJECT COMPLETED', 1.0)->code);
        $won = LeadWorkflow::update($won, ['status_code' => 'LEAD-WON'], $this->admin);
        // Won but project not completed → Won, not earned (Won never completes a project).
        $wonOpen = $this->lead('Won Open', 5);
        PartnerCommission::linkOrder($wonOpen, $this->order('PV-P-2', 1000, 'INST STRTD', 1.0)->code);
        $wonOpen = LeadWorkflow::update($wonOpen, ['status_code' => 'LEAD-WON'], $this->admin);
        // Won without any project → Won, not earned.
        $wonBare = LeadWorkflow::update($this->lead('Won Bare', 5), ['status_code' => 'LEAD-WON'], $this->admin);
        // Lost although the project is completed and paid → Lost, nothing earned.
        $lost = $this->lead('Lost Paid', 5);
        PartnerCommission::linkOrder($lost, $this->order('PV-P-3', 1500, 'PROJECT COMPLETED', 1.0)->code);
        $lost = LeadWorkflow::update($lost, ['status_code' => 'LEAD-LOST'], $this->admin);
        // Project Abort (lead abort) with a project still in progress → Lost.
        $abort = $this->lead('Aborted', 5);
        PartnerCommission::linkOrder($abort, $this->order('PV-P-4', 800, 'PROD STRTD', 0.3)->code);
        $abort = LeadWorkflow::update($abort, ['status_code' => 'MSRMT-ABRT-PV'], $this->admin);
        // No final status: the project rules still apply (completed → Won).
        $plain = $this->lead('Plain', 5);
        PartnerCommission::linkOrder($plain, $this->order('PV-P-5', 600, 'PROJECT COMPLETED', 1.0)->code);

        $s = fn (Lead $l) => PartnerCommission::summary($l->fresh());
        $this->assertSame(['won', 'earned', 10000.0], [$s($won)['outcome'], $s($won)['earned_state'], $s($won)['commission_earned']]);
        $this->assertSame(['won', 'project_not_completed', 0.0], [$s($wonOpen)['outcome'], $s($wonOpen)['earned_state'], $s($wonOpen)['commission_earned']]);
        $this->assertSame(['won', 0.0], [$s($wonBare)['outcome'], $s($wonBare)['commission_earned']]);
        $this->assertSame(['lost', 'Marked Lost', 0.0], [$s($lost)['outcome'], $s($lost)['outcome_reason'], $s($lost)['commission_earned']]);
        $this->assertSame(['lost', 'Abort - Prestige Ventures', 0.0], [$s($abort)['outcome'], $s($abort)['outcome_reason'], $s($abort)['commission_earned']]);
        $this->assertSame(['won', 3000.0], [$s($plain)['outcome'], $s($plain)['commission_earned']]);
        $this->assertSame('INST STRTD', Order::where('code', 'PV-P-2')->first()->statuses['comm']);

        // Payments: allowed on the earned Won referral, refused on Lost; existing records untouched.
        $t = $this->adminToken();
        $today = now(LeadWorkflow::timezone())->toDateString();
        $this->as($t, 'POST', '/api/admin/commission-payments', ['lead_id' => $won->id, 'amount' => 4000, 'paid_on' => $today, 'reference' => 'W-1'])->assertCreated();
        $this->as($t, 'POST', '/api/admin/commission-payments', ['lead_id' => $lost->id, 'amount' => 100, 'paid_on' => $today, 'reference' => 'L-1'])->assertUnprocessable()->assertJsonValidationErrors('lead_id');
        $this->as($t, 'POST', '/api/admin/commission-payments', ['lead_id' => $wonOpen->id, 'amount' => 100, 'paid_on' => $today, 'reference' => 'W-2'])->assertUnprocessable()->assertJsonValidationErrors('lead_id');
        $before = PartnerCommissionPayment::all()->toArray();
        LeadWorkflow::update($won->fresh(), ['status_code' => 'LEAD-WON'], $this->admin);
        $this->assertEquals($before, PartnerCommissionPayment::all()->toArray(), 'status changes never touch payments');

        // Partner dashboard: archived referrals still visible, each counted once.
        $pt = $this->partnerToken();
        $k = $this->as($pt, 'GET', '/api/partner/dashboard')->assertOk()->json('kpis');
        // Won: Won Paid (2,000 SFT), Won Open (1,000), Won Bare (no SFT), Plain (600) → 3,600 SFT; Lost: Lost Paid, Aborted.
        // Earned: Won Paid 10,000 + Plain 3,000 = 13,000; received 4,000; outstanding 9,000.
        $this->assertEquals(['total' => 6, 'won' => 4, 'lost' => 2, 'pending' => 0, 'total_sft' => 3600, 'earned' => 13000, 'received' => 4000, 'outstanding' => 9000], $k);
        $rows = collect($this->as($pt, 'GET', '/api/partner/referrals?per_page=100')->json('data'));
        $this->assertCount(6, $rows);
        $this->assertSame('lost', $rows->firstWhere('customer_name', 'Lost Paid')['outcome']);
        $this->assertSame('won', $rows->firstWhere('customer_name', 'Won Bare')['outcome']);
    }

    public function test_partners_cannot_set_lead_statuses(): void
    {
        $lead = $this->lead('Mine');
        $pt = $this->partnerToken();
        $this->as($pt, 'PUT', "/api/admin/leads/{$lead->id}", ['status_code' => 'LEAD-WON', 'version' => 1])->assertForbidden();
        $this->as(null, 'PUT', "/api/admin/leads/{$lead->id}", ['status_code' => 'LEAD-WON', 'version' => 1])->assertUnauthorized();
        $this->assertSame('LEAD-RCVD', $lead->fresh()->status_code);
    }
}
