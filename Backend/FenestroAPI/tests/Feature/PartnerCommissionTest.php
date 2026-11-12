<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\OrderManagement\Order;
use App\Models\PartnerCommissionPayment;
use App\Models\PartnerOffer;
use App\Models\User;
use App\Support\LeadWorkflow;
use App\Support\OrderManagement;
use App\Support\PartnerCommonCode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\FakesWhatsappOtp;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Partner referral commission, offers and payouts (business rules approved 2026-11-09; see
 * App\Support\PartnerCommission). Runs as production (no development OTP); WhatsApp is faked.
 */
class PartnerCommissionTest extends TestCase
{
    use RefreshDatabase;
    use FakesWhatsappOtp;

    private const PW = 'Correct-Horse-9!';

    private User $admin;

    private User $p1;

    private User $p2;

    private string $code;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'production';
        config(['partner_access.enabled' => true]);
        $this->fakeWhatsappOtp();
        Queue::fake();
        RateLimiter::clear('partner-common-code-fail-global');
        $this->admin = User::create(['name' => 'Boss', 'email' => 'boss@example.test', 'phone' => '9123477999', 'password' => self::PW, 'role' => 'admin', 'is_active' => 1]);
        $this->p1 = User::create(['name' => 'Partner One', 'phone' => '9123477001', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->p2 = User::create(['name' => 'Partner Two', 'phone' => '9123477002', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->code = PartnerCommonCode::set(null, 'Boss')['code'];
    }

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';
        parent::tearDown();
    }

    // ── helpers ────────────────────────────────────────────────────────────

    private function resetAuth(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
    }

    private function adminToken(): string
    {
        $this->resetAuth();

        return $this->postJson('/api/admin/auth/login', ['email' => 'boss@example.test', 'password' => self::PW])->assertOk()->json('token');
    }

    private function partnerToken(User $p): string
    {
        $this->resetAuth();

        return $this->postJson('/api/auth/verify-otp', ['phone' => $p->phone, 'otp' => $this->code])->assertOk()->json('token');
    }

    private function as(?string $t, string $m, string $uri, array $data = [])
    {
        $this->resetAuth();
        $this->flushHeaders();

        return $t ? $this->withToken($t)->json($m, $uri, $data) : $this->json($m, $uri, $data);
    }

    private function offer(string $t, string $name = 'Standard Partner Offer', float $rate = 5.0, bool $active = true): int
    {
        return $this->as($t, 'POST', '/api/admin/partner-offers', ['name' => $name, 'commission_rate' => $rate, 'is_active' => $active, 'description' => "{$name} terms"])->assertCreated()->json('data.id');
    }

    private function assign(string $t, User $p, int $offerId, float $rate, array $extra = [])
    {
        return $this->as($t, 'POST', "/api/admin/partners/{$p->id}/offers", ['offer_id' => $offerId, 'commission_rate' => $rate] + $extra);
    }

    private function lead(User $partner, string $name = 'Customer', ?CarbonImmutable $at = null, ?float $rate = null): Lead
    {
        $lead = LeadWorkflow::create(['client_name' => $name, 'client_phone' => '9000011'.str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT), 'type' => 'B2C',
            'referral_partner_id' => $partner->id] + ($rate !== null ? ['commission_rate' => $rate] : []), $this->admin, false, $at);

        return $lead->fresh();
    }

    /** A Customer & Orders project: invoice = sft × rate × 1.18; $paid = share of the invoice received. */
    private function order(string $code, float $sft, string $comm = 'PROD STRTD', float $paid = 0.0, float $rate = 1000): Order
    {
        $defaults = [];
        foreach (OrderManagement::statuses() as $k => $s) {
            $defaults[$k] = $s['default'];
        }
        $o = Order::create(['code' => $code, 'customer' => 'CUSTOMER '.$code, 'project' => 'PROJECT '.$code, 'phone' => '9000000999', 'confirmed' => now()->toDateString(),
            'sft' => $sft, 'rate' => $rate, 'tax' => 18, 'written_off' => 'No', 'statuses' => OrderManagement::normaliseStatuses(array_merge($defaults, ['comm' => $comm])),
            'completed_at' => $comm === 'PROJECT COMPLETED' ? now() : null]);
        if ($paid > 0) {
            $o->receipts()->create(['date' => now()->toDateString(), 'amount' => round($o->invoiceAmount() * $paid, 2), 'position' => 0]);
        }

        return $o;
    }

    private function link(string $t, Lead $lead, ?string $code, array $extra = [])
    {
        $fresh = $this->as($t, 'GET', "/api/admin/leads/{$lead->id}")->json('data');

        return $this->as($t, 'PUT', "/api/admin/leads/{$lead->id}", ['order_code' => $code, 'version' => $fresh['version'], 'status_code' => $fresh['status_code']] + $extra);
    }

    // ── 1–3: offers ──────────────────────────────────────────────────────────

    public function test_admin_manages_the_offer_catalogue_with_validation_and_partners_cannot(): void
    {
        $t = $this->adminToken();
        $id = $this->offer($t);
        $this->as($t, 'POST', '/api/admin/partner-offers', ['name' => 'Standard Partner Offer', 'commission_rate' => 5, 'is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->as($t, 'POST', '/api/admin/partner-offers', ['name' => 'Bad', 'commission_rate' => -1, 'is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('commission_rate');
        $this->as($t, 'POST', '/api/admin/partner-offers', ['name' => 'Bad', 'commission_rate' => 5, 'is_active' => true, 'starts_on' => '2026-12-01', 'ends_on' => '2026-11-01'])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $this->as($t, 'POST', '/api/admin/partner-offers', ['name' => 'Bad', 'commission_rate' => '5.123', 'is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('commission_rate');
        $this->as($t, 'PUT', "/api/admin/partner-offers/{$id}", ['name' => 'Standard Partner Offer', 'commission_rate' => 5.5, 'is_active' => false, 'promo_message' => 'Refer and earn'])
            ->assertOk()->assertJsonPath('data.commission_rate', 5.5)->assertJsonPath('data.is_active', false);
        $this->assertSame(1, PartnerOffer::count());

        $pt = $this->partnerToken($this->p1);
        foreach ([['GET', '/api/admin/partner-offers'], ['POST', '/api/admin/partner-offers'], ['PUT', "/api/admin/partner-offers/{$id}"], ['POST', "/api/admin/partners/{$this->p1->id}/offers"], ['GET', '/api/admin/partner-offers/assignments']] as [$m, $u]) {
            $this->as($pt, $m, $u, ['name' => 'X', 'commission_rate' => 99, 'is_active' => true, 'offer_id' => $id])->assertForbidden();
        }
    }

    public function test_assigning_an_offer_customises_it_supersedes_the_previous_one_and_keeps_history(): void
    {
        $t = $this->adminToken();
        $std = $this->offer($t, 'Standard Partner Offer', 5);
        $prem = $this->offer($t, 'Premium Partner Offer', 6);
        $inactive = $this->offer($t, 'Old Offer', 4, false);

        $this->assign($t, $this->p1, $std, 5.25, ['description' => 'Custom for One', 'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(), 'promo_message' => 'Bonus month'])
            ->assertCreated()->assertJsonPath('data.commission_rate', 5.25)->assertJsonPath('data.name', 'Standard Partner Offer')->assertJsonPath('data.description', 'Custom for One');
        $this->assign($t, $this->p1, $prem, 6.0)->assertCreated();
        $this->assign($t, $this->p1, $inactive, 4.0)->assertUnprocessable()->assertJsonValidationErrors('offer_id');
        $this->assign($t, $this->p1, $std, -2)->assertUnprocessable()->assertJsonValidationErrors('commission_rate');

        $h = $this->as($t, 'GET', "/api/admin/partners/{$this->p1->id}/offers")->assertOk();
        $h->assertJsonPath('current.name', 'Premium Partner Offer')->assertJsonPath('current.commission_rate', 6)->assertJsonCount(2, 'history');
        $this->assertSame(['active', 'superseded'], array_column($h->json('history'), 'status'));
        $this->assertSame('Boss', $h->json('history.1.assigned_by'));

        $pending = User::create(['name' => 'Pending', 'phone' => '9123477003', 'role' => 'referral_partner', 'is_active' => null]);
        $this->assign($t, $pending, $std, 5)->assertUnprocessable();
        $this->as($t, 'POST', "/api/admin/partners/{$this->p1->id}/offers/end")->assertOk()->assertJsonPath('ended', 1);
        $this->as($t, 'GET', "/api/admin/partners/{$this->p1->id}/offers")->assertJsonPath('current', null)->assertJsonCount(2, 'history');
    }

    public function test_partner_sees_their_current_offer_read_only(): void
    {
        $t = $this->adminToken();
        $this->assign($t, $this->p1, $this->offer($t), 5.75, ['promo_message' => 'Festive bonus', 'ends_on' => now()->addMonths(2)->toDateString()])->assertCreated();
        $pt = $this->partnerToken($this->p1);
        $this->as($pt, 'GET', '/api/partner/dashboard')->assertOk()
            ->assertJsonPath('offer.name', 'Standard Partner Offer')->assertJsonPath('offer.commission_rate', 5.75)->assertJsonPath('offer.promo_message', 'Festive bonus')->assertJsonPath('offer.state', 'active')
            ->assertJsonMissingPath('offer.assigned_by');
        $this->as($this->partnerToken($this->p2), 'GET', '/api/partner/dashboard')->assertOk()->assertJsonPath('offer', null);
    }

    // ── 5–7: lead commission rate ────────────────────────────────────────────

    public function test_new_referrals_default_to_the_partners_offer_rate_admin_can_override_and_offers_are_not_retroactive(): void
    {
        $t = $this->adminToken();
        $this->assign($t, $this->p1, $this->offer($t), 5.0)->assertCreated();

        // Partner portal submission → offer rate.
        $pt = $this->partnerToken($this->p1);
        $id = $this->as($pt, 'POST', '/api/leads', ['client_name' => 'Portal Lead', 'client_phone' => '9000012001', 'type' => 'B2C'])->assertCreated()->json('data.id');
        $this->assertSame('5.00', Lead::find($id)->commission_rate);
        $this->assertNotNull(Lead::find($id)->offer_assignment_id);

        // Admin New Lead: default (blank) vs explicit override; partner without an offer → unassigned.
        $a = $this->as($t, 'POST', '/api/admin/leads', ['client_name' => 'Default', 'client_phone' => '9000012002', 'type' => 'B2C', 'referral_partner_id' => $this->p1->id])->assertCreated();
        $a->assertJsonPath('data.commission.commission_rate', 5);
        $b = $this->as($t, 'POST', '/api/admin/leads', ['client_name' => 'Override', 'client_phone' => '9000012003', 'type' => 'B2C', 'referral_partner_id' => $this->p1->id, 'commission_rate' => 4.25])->assertCreated();
        $b->assertJsonPath('data.commission.commission_rate', 4.25);
        $this->as($t, 'POST', '/api/admin/leads', ['client_name' => 'NoOffer', 'client_phone' => '9000012004', 'type' => 'B2C', 'referral_partner_id' => $this->p2->id])->assertCreated()->assertJsonPath('data.commission.commission_rate', null);
        $this->as($t, 'POST', '/api/admin/leads', ['client_name' => 'Bad', 'client_phone' => '9000012005', 'type' => 'B2C', 'commission_rate' => -3])->assertUnprocessable()->assertJsonValidationErrors('commission_rate');

        // A new offer changes only NEW referrals.
        $this->assign($t, $this->p1, $this->offer($t, 'Premium Partner Offer', 6), 6.0)->assertCreated();
        $this->assertSame('5.00', Lead::find($id)->commission_rate);
        $this->assertSame('4.25', Lead::find($b->json('data.id'))->commission_rate);
        $this->assertSame('6.00', $this->lead($this->p1, 'After new offer')->commission_rate);

        // Edit the rate on one lead; status changes keep it; history records it.
        $lead = Lead::find($a->json('data.id'));
        $this->as($t, 'PUT', "/api/admin/leads/{$lead->id}", ['commission_rate' => 5.5, 'status_code' => $lead->status_code, 'version' => $lead->version])->assertOk()->assertJsonPath('data.commission.commission_rate', 5.5);
        $lead->refresh();
        $this->as($t, 'PUT', "/api/admin/leads/{$lead->id}", ['status_code' => 'ATT-1-NP', 'version' => $lead->version])->assertOk()->assertJsonPath('data.commission.commission_rate', 5.5);
        $events = $this->as($t, 'GET', "/api/admin/leads/{$lead->id}/history")->json('data');
        $this->assertContains('commission_updated', array_column($events, 'event'));
    }

    // ── 8–10: SFT and estimated commission ──────────────────────────────────

    public function test_eligible_sft_comes_from_the_linked_project_with_an_admin_override(): void
    {
        $t = $this->adminToken();
        $lead = $this->lead($this->p1, 'Sft Lead', null, 5.0);
        $this->assertNull(LeadWorkflow::present($lead)['commission']['eligible_sft']);
        $this->order('PV-T-001', 2000);

        $r = $this->link($t, $lead, 'PV-T-001')->assertOk();
        $r->assertJsonPath('data.commission.eligible_sft', 2000)->assertJsonPath('data.commission.sft_source', 'project')->assertJsonPath('data.commission.estimated_commission', 10000);
        $this->assertSame($lead->id, Order::where('code', 'PV-T-001')->value('lead_id'));

        $r = $this->link($t, $lead, 'PV-T-001', ['eligible_sft_override' => 1800])->assertOk();
        $r->assertJsonPath('data.commission.eligible_sft', 1800)->assertJsonPath('data.commission.sft_source', 'override')->assertJsonPath('data.commission.project_sft', 2000)->assertJsonPath('data.commission.estimated_commission', 9000);

        // One project per referral.
        $other = $this->lead($this->p2, 'Other');
        $this->link($t, $other, 'PV-T-001')->assertStatus(409);
        $this->link($t, $other, 'NOPE')->assertUnprocessable()->assertJsonValidationErrors('order_code');
        // Unlink.
        $this->link($t, $lead, null)->assertOk()->assertJsonPath('data.commission.project', null)->assertJsonPath('data.commission.eligible_sft', 1800);
        $this->assertNull(Order::where('code', 'PV-T-001')->value('lead_id'));
        // Linkable list shows unlinked projects only (plus the lead's own).
        $this->assertContains('PV-T-001', array_column($this->as($t, 'GET', '/api/admin/leads/linkable-orders')->json('data'), 'code'));
    }

    public function test_outcomes_and_earned_commission_follow_the_project_and_customer_payment(): void
    {
        $cases = [
            // [comm, paid share, lifecycle change, outcome, earned_state, earned]
            ['PROD STRTD', 1.0, null, 'pending', 'not_won', 0],
            ['PROJECT COMPLETED', 0.5, null, 'won', 'awaiting_customer_payment', 0],
            ['PROJECT COMPLETED', 1.0, null, 'won', 'earned', 10000],
            ['PROJECT ABORT', 0.3, null, 'lost', 'not_won', 0],
        ];
        foreach ($cases as $i => [$comm, $paid, , $outcome, $state, $earned]) {
            $lead = $this->lead($this->p1, "Case {$i}", null, 5.0);
            $this->order("PV-O-{$i}", 2000, $comm, $paid);
            \App\Support\PartnerCommission::linkOrder($lead, "PV-O-{$i}");
            $s = LeadWorkflow::present($lead->fresh())['commission'];
            $this->assertSame([$outcome, $state, (float) $earned], [$s['outcome'], $s['earned_state'], $s['commission_earned']], "case {$i} ({$comm}, {$paid})");
        }
        // No project: archived / closed → lost; in progress → pending; missing rate on a won project.
        $archived = LeadWorkflow::update($this->lead($this->p1, 'Archived'), ['status_code' => 'MSRMT-ABRT-CL'], $this->admin);
        $this->assertSame('lost', LeadWorkflow::present($archived)['commission']['outcome']);
        $closed = $this->lead($this->p1, 'Closed');
        foreach (['ATT-1-CALL-LATER', 'ATT-2-CALL-LATER', 'ATT-3-CALL-LATER'] as $c) {
            $closed = LeadWorkflow::update($closed, ['status_code' => $c], $this->admin);
        }
        $this->assertSame('lost', LeadWorkflow::present($closed)['commission']['outcome']);
        $this->assertSame('pending', LeadWorkflow::present($this->lead($this->p1, 'Open'))['commission']['outcome']);
        $noRate = $this->lead($this->p2, 'No rate');
        $this->order('PV-O-9', 1000, 'PROJECT COMPLETED', 1.0);
        \App\Support\PartnerCommission::linkOrder($noRate, 'PV-O-9');
        $this->assertSame('rate_missing', LeadWorkflow::present($noRate->fresh())['commission']['earned_state']);
    }

    // ── 13–14: payments ──────────────────────────────────────────────────────

    public function test_commission_payments_are_capped_unique_derived_from_the_lead_and_voidable(): void
    {
        $t = $this->adminToken();
        $lead = $this->lead($this->p1, 'Paid Lead', null, 5.0);
        $this->order('PV-P-1', 2000, 'PROJECT COMPLETED', 1.0);
        \App\Support\PartnerCommission::linkOrder($lead, 'PV-P-1');
        $notEarned = $this->lead($this->p1, 'Open', null, 5.0);
        $today = now(LeadWorkflow::timezone())->toDateString();

        $this->assertSame([$lead->id], array_column($this->as($t, 'GET', '/api/admin/commission-payments/payable')->json('data'), 'lead_id'));
        $this->as($t, 'POST', '/api/admin/commission-payments', ['lead_id' => $notEarned->id, 'amount' => 100, 'paid_on' => $today, 'reference' => 'X1'])->assertUnprocessable()->assertJsonValidationErrors('lead_id');
        $this->as($t, 'POST', '/api/admin/commission-payments', ['lead_id' => $lead->id, 'amount' => 10000.01, 'paid_on' => $today, 'reference' => 'NEFT-1'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->as($t, 'POST', '/api/admin/commission-payments', ['lead_id' => $lead->id, 'amount' => 100, 'paid_on' => now()->addDays(2)->toDateString(), 'reference' => 'NEFT-1'])->assertUnprocessable()->assertJsonValidationErrors('paid_on');
        // partner_id in the request is ignored: the partner is the lead's.
        $this->as($t, 'POST', '/api/admin/commission-payments', ['lead_id' => $lead->id, 'amount' => 6000, 'paid_on' => $today, 'reference' => 'NEFT-1', 'partner_id' => $this->p2->id])->assertCreated()->assertJsonPath('data.partner_id', $this->p1->id);
        $this->as($t, 'POST', '/api/admin/commission-payments', ['lead_id' => $lead->id, 'amount' => 100, 'paid_on' => $today, 'reference' => 'NEFT-1'])->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->as($t, 'POST', '/api/admin/commission-payments', ['lead_id' => $lead->id, 'amount' => 4000.01, 'paid_on' => $today, 'reference' => 'NEFT-2'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $second = $this->as($t, 'POST', '/api/admin/commission-payments', ['lead_id' => $lead->id, 'amount' => 4000, 'paid_on' => $today, 'reference' => 'NEFT-2'])->assertCreated()->json('data.id');

        $s = LeadWorkflow::present($lead->fresh())['commission'];
        $this->assertSame([10000.0, 10000.0, 0.0], [$s['commission_earned'], $s['commission_received'], $s['commission_outstanding']]);
        $this->as($t, 'POST', "/api/admin/commission-payments/{$second}/void", ['reason' => 'Entered twice'])->assertOk()->assertJsonPath('data.status', 'void');
        $s = LeadWorkflow::present($lead->fresh())['commission'];
        $this->assertSame([6000.0, 4000.0], [$s['commission_received'], $s['commission_outstanding']]);
        $this->assertSame(2, PartnerCommissionPayment::count()); // voided, not deleted

        // Partner sees the payments read-only and cannot record or void.
        $pt = $this->partnerToken($this->p1);
        $this->as($pt, 'GET', '/api/partner/commission-payments')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('total_paid', 6000)->assertJsonMissingPath('data.0.recorded_by');
        $this->as($pt, 'POST', '/api/admin/commission-payments', ['lead_id' => $lead->id, 'amount' => 1, 'paid_on' => $today, 'reference' => 'P'])->assertForbidden();
        $this->as($pt, 'POST', "/api/admin/commission-payments/{$second}/void", ['reason' => 'x'])->assertForbidden();
    }

    // ── 11–12: KPIs and the period ──────────────────────────────────────────

    public function test_dashboard_kpis_reconcile_with_the_referrals_and_follow_the_date_range(): void
    {
        $tz = LeadWorkflow::timezone();
        $now = CarbonImmutable::now($tz);
        $won = $this->lead($this->p1, 'Won Paid', $now->subDays(3)->utc(), 5.0);
        $this->order('PV-K-1', 2000, 'PROJECT COMPLETED', 1.0);
        \App\Support\PartnerCommission::linkOrder($won, 'PV-K-1');
        $wonDue = $this->lead($this->p1, 'Won Due', $now->subDays(4)->utc(), 6.0);
        $this->order('PV-K-2', 1000, 'PROJECT COMPLETED', 0.5);
        \App\Support\PartnerCommission::linkOrder($wonDue, 'PV-K-2');
        $lost = $this->lead($this->p1, 'Lost', $now->subDays(5)->utc(), 5.0);
        $this->order('PV-K-3', 500, 'PROJECT ABORT', 0.3);
        \App\Support\PartnerCommission::linkOrder($lost, 'PV-K-3');
        $this->lead($this->p1, 'Pending', $now->subDays(1)->utc(), 5.0);
        $old = $this->lead($this->p1, 'Old Won', $now->startOfMonth()->subMonthsNoOverflow(3)->addDays(2)->utc(), 5.0); // before the default period
        $this->order('PV-K-4', 400, 'PROJECT COMPLETED', 1.0);
        \App\Support\PartnerCommission::linkOrder($old, 'PV-K-4');
        $this->lead($this->p2, 'Someone else', $now->subDays(2)->utc(), 9.0);
        PartnerCommissionPayment::create(['partner_id' => $this->p1->id, 'lead_id' => $won->id, 'lead_no' => $won->lead_no, 'amount' => 2500, 'paid_on' => $now->toDateString(), 'reference' => 'R1', 'status' => 'paid']);

        $pt = $this->partnerToken($this->p1);
        $d = $this->as($pt, 'GET', '/api/partner/dashboard')->assertOk();
        $d->assertJsonPath('range.from', $now->startOfMonth()->subMonthsNoOverflow(2)->toDateString())->assertJsonPath('range.to', $now->toDateString())->assertJsonPath('range.is_default', true);
        $this->assertEquals(['total' => 4, 'won' => 2, 'lost' => 1, 'pending' => 1, 'total_sft' => 3000, 'earned' => 10000, 'received' => 2500, 'outstanding' => 7500], $d->json('kpis'));

        // KPIs = the referral rows of the same period.
        $rows = $this->as($pt, 'GET', '/api/partner/referrals?per_page=100')->assertOk()->json('data');
        $this->assertCount(4, $rows);
        $this->assertEquals(10000, array_sum(array_column($rows, 'commission_earned')));
        $this->assertEquals(2500, array_sum(array_column($rows, 'commission_received')));
        $this->assertNotContains('Someone else', array_column($rows, 'customer_name'));
        $wonRow = collect($rows)->firstWhere('customer_name', 'Won Paid');
        $this->assertEquals([2000, 5, 10000, 'won', 'PROJECT COMPLETED', 'Partner One'], [$wonRow['eligible_sft'], $wonRow['commission_rate'], $wonRow['estimated_commission'], $wonRow['outcome'], $wonRow['project_stage'], $wonRow['referred_by']]);

        // A custom period includes the old referral; a narrow one excludes everything.
        $from = $now->startOfMonth()->subMonthsNoOverflow(4)->toDateString();
        $this->as($pt, 'GET', "/api/partner/dashboard?from={$from}&to={$now->toDateString()}")->assertJsonPath('kpis.total', 5)->assertJsonPath('kpis.earned', 12000);
        $this->as($pt, 'GET', '/api/partner/dashboard?from=2020-01-01&to=2020-01-31')->assertJsonPath('kpis.total', 0)->assertJsonPath('kpis.earned', 0);
        $this->as($pt, 'GET', '/api/partner/dashboard?from=2026-11-10&to=2026-11-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->as($pt, 'GET', '/api/partner/commission-payments')->assertJsonCount(1, 'data');
        $this->as($pt, 'GET', '/api/partner/commission-payments?from=2020-01-01&to=2020-01-31')->assertJsonCount(0, 'data');
    }

    public function test_referrals_table_searches_filters_sorts_and_paginates(): void
    {
        $now = CarbonImmutable::now(LeadWorkflow::timezone());
        foreach (range(1, 12) as $i) {
            $this->lead($this->p1, sprintf('Customer %02d', $i), $now->subDays($i)->utc(), (float) $i);
        }
        $won = $this->lead($this->p1, 'Zeta Builders', $now->subHours(2)->utc(), 5.0);
        $this->order('PV-S-1', 300, 'PROJECT COMPLETED', 1.0);
        \App\Support\PartnerCommission::linkOrder($won, 'PV-S-1');
        $pt = $this->partnerToken($this->p1);

        $p = $this->as($pt, 'GET', '/api/partner/referrals')->assertOk();
        $p->assertJsonPath('meta.total', 13)->assertJsonPath('meta.last_page', 2)->assertJsonCount(10, 'data')->assertJsonPath('data.0.customer_name', 'Zeta Builders');
        $this->as($pt, 'GET', '/api/partner/referrals?page=2')->assertJsonCount(3, 'data');
        $this->as($pt, 'GET', '/api/partner/referrals?q=customer 0')->assertJsonPath('meta.total', 9);
        $this->as($pt, 'GET', '/api/partner/referrals?q=PV-S-1')->assertJsonPath('meta.total', 1);
        $this->as($pt, 'GET', '/api/partner/referrals?q='.$won->lead_no)->assertJsonPath('data.0.customer_name', 'Zeta Builders');
        $this->as($pt, 'GET', '/api/partner/referrals?outcome=won')->assertJsonPath('meta.total', 1)->assertJsonPath('meta.counts.pending', 12);
        $this->as($pt, 'GET', '/api/partner/referrals?sort=commission_rate&dir=desc')->assertJsonPath('data.0.commission_rate', 12);
        $this->as($pt, 'GET', '/api/partner/referrals?sort=customer&dir=asc')->assertJsonPath('data.0.customer_name', 'Customer 01');
        $this->as($pt, 'GET', '/api/partner/referrals?sort=estimated_commission&dir=desc')->assertJsonPath('data.0.estimated_commission', 1500);
        $this->as($pt, 'GET', '/api/partner/referrals?sort=hack')->assertUnprocessable();
    }

    // ── 15–17: read-only and isolation ───────────────────────────────────────

    public function test_dashboard_analytics_reconcile_with_the_kpis_and_all_time_and_offer_endpoints_are_scoped(): void
    {
        $tz = LeadWorkflow::timezone();
        $now = CarbonImmutable::now($tz);
        $t = $this->adminToken();
        $this->assign($t, $this->p1, $this->offer($t), 5.0)->assertCreated();
        $won = $this->lead($this->p1, 'Won Paid', $now->subDays(3)->utc(), 5.0);
        $this->order('PV-A-1', 2000, 'PROJECT COMPLETED', 1.0);
        \App\Support\PartnerCommission::linkOrder($won, 'PV-A-1');
        $this->lead($this->p1, 'Pending', $now->subDays(1)->utc(), 5.0);
        $old = $this->lead($this->p1, 'Old', $now->startOfMonth()->subMonthsNoOverflow(6)->addDays(1)->utc(), 5.0); // outside the default period
        $this->lead($this->p2, 'Someone else', $now->subDays(2)->utc(), 9.0);
        PartnerCommissionPayment::create(['partner_id' => $this->p1->id, 'lead_id' => $won->id, 'lead_no' => $won->lead_no, 'amount' => 4000, 'paid_on' => $now->toDateString(), 'reference' => 'A1', 'status' => 'paid']);
        PartnerCommissionPayment::create(['partner_id' => $this->p1->id, 'lead_id' => $old->id, 'lead_no' => $old->lead_no, 'amount' => 0.01, 'paid_on' => $now->toDateString(), 'reference' => 'A2', 'status' => 'void']);
        $pt = $this->partnerToken($this->p1);

        // Analytics: three monthly buckets for the default period, totals equal to the KPIs.
        $d = $this->as($pt, 'GET', '/api/partner/dashboard')->assertOk();
        $a = $d->json('analytics');
        $this->assertSame('month', $a['unit']);
        $this->assertCount(3, $a['series']);
        $this->assertSame($now->format('Y-m'), end($a['series'])['key']);
        foreach (['total', 'won', 'lost', 'pending', 'earned', 'received'] as $f) {
            $this->assertEquals($d->json("kpis.$f"), array_sum(array_column($a['series'], $f)), $f);
        }
        $this->assertEquals($d->json('kpis.total_sft'), array_sum(array_column($a['series'], 'sft')));
        $this->assertEquals(2, array_sum(array_column($a['stages'], 'count')));
        $this->assertSame('PROJECT COMPLETED', collect($a['stages'])->firstWhere('source', 'project')['stage']);

        // A long custom period is bucketed by quarter; the analytics follow the period.
        $long = $this->as($pt, 'GET', '/api/partner/dashboard?from=2023-01-01&to='.$now->toDateString())->assertOk();
        $this->assertSame('quarter', $long->json('analytics.unit'));
        $this->assertEquals(3, array_sum(array_column($long->json('analytics.series'), 'total')));

        // period=all: the whole history for Referrals and Commission Payments (still only this partner's).
        $all = $this->as($pt, 'GET', '/api/partner/referrals?period=all&per_page=100')->assertOk();
        $all->assertJsonPath('meta.total', 3)->assertJsonPath('range.label', 'All time')->assertJsonPath('range.is_all', true);
        $this->assertNotContains('Someone else', array_column($all->json('data'), 'customer_name'));
        $this->as($pt, 'GET', '/api/partner/referrals')->assertJsonPath('meta.total', 2);
        $this->as($pt, 'GET', '/api/partner/commission-payments?period=all')->assertJsonCount(2, 'data')->assertJsonPath('total_paid', 4000);
        $this->as($pt, 'GET', '/api/partner/dashboard?period=all')->assertJsonPath('kpis.total', 3)->assertJsonPath('kpis.outstanding', 6000);
        $this->as($pt, 'GET', '/api/partner/referrals?period=all&from=2026-01-01')->assertUnprocessable();
        $this->as($pt, 'GET', '/api/partner/referrals?period=everything')->assertUnprocessable();

        // Offer banner endpoint: own offer only; none for a partner without one; partners only.
        $this->as($pt, 'GET', '/api/partner/offer?partner_id='.$this->p2->id)->assertOk()->assertJsonPath('offer.commission_rate', 5);
        $this->as($this->partnerToken($this->p2), 'GET', '/api/partner/offer')->assertOk()->assertJsonPath('offer', null);
        $this->as($t, 'GET', '/api/partner/offer')->assertForbidden();
        $this->as(null, 'GET', '/api/partner/offer')->assertUnauthorized();
        $this->assertContains($this->as($pt, 'POST', '/api/partner/offer')->status(), [404, 405]);
    }

    public function test_partners_only_ever_see_their_own_records_and_cannot_change_financial_or_lead_data(): void
    {
        $t = $this->adminToken();
        $this->assign($t, $this->p2, $this->offer($t), 7.0)->assertCreated();
        $mine = $this->lead($this->p1, 'Mine', null, 5.0);
        $theirs = $this->lead($this->p2, 'Theirs', null, 7.0);
        $this->order('PV-I-2', 1000, 'PROJECT COMPLETED', 1.0);
        \App\Support\PartnerCommission::linkOrder($theirs, 'PV-I-2');
        PartnerCommissionPayment::create(['partner_id' => $this->p2->id, 'lead_id' => $theirs->id, 'lead_no' => $theirs->lead_no, 'amount' => 1000, 'paid_on' => now()->toDateString(), 'reference' => 'T1', 'status' => 'paid']);

        $pt = $this->partnerToken($this->p1);
        // Spoofed partner ids are ignored everywhere.
        foreach (['/api/partner/referrals', '/api/partner/referrals?partner_id='.$this->p2->id, '/api/partner/referrals?referral_partner_id='.$this->p2->id] as $u) {
            $this->assertSame(['Mine'], array_column($this->as($pt, 'GET', $u)->assertOk()->json('data'), 'customer_name'));
        }
        $this->as($pt, 'GET', '/api/partner/dashboard?partner_id='.$this->p2->id)->assertJsonPath('offer', null)->assertJsonPath('kpis.total', 1)->assertJsonPath('kpis.received', 0);
        $this->as($pt, 'GET', '/api/partner/commission-payments?partner_id='.$this->p2->id)->assertJsonCount(0, 'data');

        // No write paths for partners.
        foreach ([['PUT', "/api/admin/leads/{$mine->id}", ['commission_rate' => 99, 'version' => 1]], ['PUT', "/api/admin/leads/{$theirs->id}", ['order_code' => 'PV-I-2', 'version' => 1]],
            ['GET', "/api/admin/leads/{$theirs->id}", []], ['GET', '/api/admin/commission-payments', []], ['GET', "/api/admin/partners/{$this->p2->id}/offers", []],
            ['POST', "/api/admin/partners/{$this->p1->id}/offers", ['offer_id' => 1, 'commission_rate' => 99]], ['GET', '/api/admin/leads/linkable-orders', []]] as [$m, $u, $b]) {
            $this->as($pt, $m, $u, $b)->assertForbidden();
        }
        foreach (['POST', 'PUT', 'DELETE'] as $m) {
            $this->assertContains($this->as($pt, $m, '/api/partner/referrals')->status(), [404, 405]);
        }
        $this->assertSame('5.00', $mine->fresh()->commission_rate);

        // Admin outside a partner session has no partner dashboard; signed out → 401.
        $this->as($t, 'GET', '/api/partner/dashboard')->assertForbidden();
        $this->as(JWTAuth::fromUser($this->p1), 'GET', '/api/partner/dashboard')->assertOk(); // plain partner token still scoped to itself
        $this->as(null, 'GET', '/api/partner/referrals')->assertUnauthorized();
        $pending = User::create(['name' => 'Pending', 'phone' => '9123477004', 'role' => 'referral_partner', 'is_active' => null]);
        $this->assertContains($this->as(JWTAuth::fromUser($pending), 'GET', '/api/partner/dashboard')->status(), [401, 403]); // refused either way
    }
}
