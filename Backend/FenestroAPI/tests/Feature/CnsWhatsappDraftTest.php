<?php

namespace Tests\Feature;

use App\Models\OrderManagement\Order;
use App\Models\User;
use App\Support\OrderManagement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** PROJ STATUS COMM drafts (10 approved messages, 2026-10-21). */
class CnsWhatsappDraftTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private const SIGN_ADMIN = "Regards,\nPrestige Ventures – Admin\nA uPVC Windows & Doors Manufacturing Company";

    private const SIGN_FINANCE = "Regards,\nPrestige Ventures - Finance & Accounts\nA uPVC Windows & Doors Manufacturing Company";

    /** An approved Customer & Orders message (config/whatsapp_messages.php) filled with the given values. */
    private function msg(string $key, array $values): string
    {
        $vars = [];
        foreach ($values as $k => $v) {
            $vars['{'.$k.'}'] = $v;
        }

        return strtr(config("whatsapp_messages.order.$key.text"), $vars);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['cns.whatsapp.test_recipient' => null, 'cns.whatsapp.google_review_url' => null]);
        $admin = User::create(['name' => 'Admin', 'email' => 'a@example.test', 'phone' => '9000000001', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
        $this->token = auth('api')->login($admin);
    }

    private function statuses(array $overrides = []): array
    {
        $out = [];
        foreach (config('cns.statuses') as $key => $s) {
            if ($s['enabled'] ?? true) {
                $out[$key] = $s['default'];
            }
        }

        return array_merge($out, $overrides);
    }

    private function order(array $overrides = []): array
    {
        return array_merge([
            'id' => 'PV-2610-001', 'customer' => 'ANAND RAO', 'project' => 'LAKE HOUSE', 'phone' => '9876543210',
            'confirmed' => '2026-10-02', 'installationDate' => '2026-11-15', 'sft' => 100, 'rate' => 1000, 'tax' => 18,
            'receipts' => [
                ['date' => '2026-10-02', 'amount' => 35400, 'notes' => 'ADVANCE'],
                ['date' => '2026-10-12', 'amount' => 20000, 'notes' => 'PART'],
            ],
            'writtenOff' => 'No', 'remarks' => '', 'statuses' => $this->statuses(), 'completedAt' => null,
        ], $overrides);
    }

    private function create(array $overrides = []): void
    {
        $this->withToken($this->token)->postJson('/api/admin/order-management/orders', $this->order($overrides))->assertCreated();
    }

    private function saveStatuses(string $code, array $statusOverrides, array $orderOverrides = [])
    {
        return $this->withToken($this->token)->putJson(
            "/api/admin/order-management/orders/$code",
            $this->order(['id' => $code, 'statuses' => $this->statuses($statusOverrides)] + $orderOverrides)
        );
    }

    private function draftFor(string $value, array $orderOverrides = [], string $code = 'PV-2610-001'): array
    {
        return $this->saveStatuses($code, ['comm' => $value], $orderOverrides)->assertOk()->json('whatsapp_drafts.0') ?? [];
    }

    public function test_comm_dropdown_offers_exactly_the_17_options(): void
    {
        $data = $this->withToken($this->token)->getJson('/api/admin/order-management/data')->json('config');
        $cfg = collect($data['statuses'])->keyBy('key');
        $this->assertSame(['QSHARE', 'ADV RCVD', 'PART PAY RCVD', 'FULL PAY RCVD', 'MATRL ARIVD', 'PROD STRTD', 'PRODUCTION COMPLETED', 'INST SCHD', 'INST STRTD', 'HAND OVER', 'FEEDBACK REQ', 'INSTAL DELAY',
            'INST POSTPONED', 'INST RESCHD', 'YET TO SHARE', 'PROJECT COMPLETED', 'PROJECT ABORT'], $cfg['comm']['options']);
        // NO is only the stored "no status yet" value (shown as a placeholder), never an option.
        $this->assertSame('YET TO SHARE', $cfg['comm']['def']);
        $this->assertSame(['NO', 'YES', 'YET TO START'], $cfg['comm']['legacy']); // kept on older records, never offered
        $this->assertSame(['NO' => 'YET TO SHARE', 'YET TO START' => 'YET TO SHARE'], (array) $cfg['comm']['legacy_labels']);
        $this->assertNotContains('YET TO SHARE', $cfg['comm']['done']);
        $this->assertNotContains('YET TO START', $cfg['comm']['done']);   // red by default
        $this->assertNotContains('NO', $cfg['comm']['done']);         // NO is red (pending)
        foreach (['QSHARE', 'HAND OVER', 'INST SCHD', 'INST POSTPONED', 'INST RESCHD'] as $step) {
            $this->assertContains($step, $cfg['comm']['done']);        // communication steps are green
        }
        $this->assertSame(['PROJECT COMPLETED', 'PROJECT ABORT'], $data['completion_values']);
        $this->assertSame(['PROJECT ABORT'], $data['archive_values']);
        $this->assertSame(96, $data['comm_fresh_hours']);
        // The 8 workbook statuses; PRODUCTION STATUS removed (PROD HARDWARE AVL / PRODUCTION DOC SHARED stay).
        $this->assertSame(['comm', 'profile', 'sizeqc', 'glass', 'prodHardware', 'installHardware', 'docs', 'exceptions'], $cfg->keys()->all());
    }

    public function test_each_approved_message_with_real_order_values(): void
    {
        config(['cns.whatsapp.google_review_url' => 'https://g.page/r/example-review']);
        $this->create();
        $v = ['customer_name' => 'ANAND RAO', 'project_name' => 'LAKE HOUSE'];
        // Every PROJ STATUS COMM message (COMMUNICATION.docx → Customer & Orders), filled from the order.
        $expected = [
            'QSHARE'         => $this->msg('quotation_shared', $v),
            'ADV RCVD'       => $this->msg('advance_received', $v + ['amount' => '35,400']),   // the advance (first payment)
            'PART PAY RCVD'  => $this->msg('part_payment_received', $v + ['amount' => '20,000']), // the latest payment
            'FULL PAY RCVD'  => $this->msg('full_payment_received', $v),
            'MATRL ARIVD'    => $this->msg('material_arrived', $v),
            'PROD STRTD'     => $this->msg('production_started', $v),
            'PRODUCTION COMPLETED' => $this->msg('production_completed', $v),
            'INST SCHD'      => $this->msg('installation_scheduled', $v + ['date' => '15 Nov 2026']),
            'INST STRTD'     => $this->msg('installation_started', $v),
            'HAND OVER'      => $this->msg('handover_completed', $v),
            'FEEDBACK REQ'   => $this->msg('feedback_request', $v + ['feedback_link' => 'https://g.page/r/example-review']),
            'INSTAL DELAY'   => $this->msg('installation_delayed_internal', $v),
            'INST POSTPONED' => $this->msg('installation_postponed_customer', $v),
            'INST RESCHD'    => $this->msg('installation_rescheduled_customer', $v + ['date' => '15 Nov 2026']),
        ];
        $this->assertSame(array_keys($expected), array_keys(config('cns.whatsapp.templates.comm')));
        foreach ($expected as $value => $text) {
            $this->saveStatuses('PV-2610-001', ['comm' => 'NO'])->assertOk(); // back to NO so each pick is a change
            $d = $this->draftFor($value);
            $this->assertSame($text, $d['text'], $value);
            $this->assertSame('919876543210', $d['phone'], $value);
            $this->assertSame('https://wa.me/919876543210?text='.rawurlencode($text), $d['url'], $value);
            $this->assertSame([], $d['missing']);
            $this->assertStringNotContainsString('{', $d['text']);
        }
        // The approved wording itself (spot checks).
        $this->assertSame("Dear ANAND RAO,\nThank you. We have received your advance payment of ₹35,400 towards LAKE HOUSE towards uPVC Windows & Doors order.\n\nYour payment has been recorded successfully.\n\n".self::SIGN_FINANCE, $expected['ADV RCVD']);
        $this->assertSame("Dear ANAND RAO,\nInstallation of the uPVC Windows & Doors for LAKE HOUSE is scheduled for 15 Nov 2026.\n\nOur team will coordinate with you before arrival.\n\n".self::SIGN_ADMIN, $expected['INST SCHD']);
        // PRODUCTION COMPLETED: exactly the wording requested on 2026-11-18, with the order's project name.
        $this->assertSame("Dear Customer,\n\nWe are pleased to inform you that the production of uPVC windows and doors for your LAKE HOUSE has been completed.\n\nWe will communicate the installation schedule shortly.\n\nThank you for choosing Prestige Ventures!\n\nPrestige Ventures - Admin", $expected['PRODUCTION COMPLETED']);
    }

    public function test_production_completed_is_saved_green_and_never_completes_or_archives_the_project(): void
    {
        $this->create();
        $d = $this->draftFor('PRODUCTION COMPLETED');
        $order = Order::where('code', 'PV-2610-001')->first();
        $this->assertSame('PRODUCTION COMPLETED', $order->statuses['comm']);
        $this->assertSame('919876543210', $d['phone']); // the customer's own number
        $this->assertStringContainsString('for your LAKE HOUSE has been completed.', $d['text']);
        $this->assertNull($order->completed_at, 'production completed is progress, not project completion');
        $this->assertFalse($order->isArchived());
        $this->assertContains('PRODUCTION COMPLETED', config('cns.statuses.comm.done')); // green like the other selected statuses (4-day rule)

        // A missing project name never produces a message: the save is refused with a clear field error,
        // and the message itself can never be filled without it (older records saved without a project name).
        $this->saveStatuses('PV-2610-001', ['comm' => 'NO'])->assertOk();
        $this->saveStatuses('PV-2610-001', ['comm' => 'PRODUCTION COMPLETED'], ['project' => ''])->assertStatus(422)->assertJsonValidationErrors('project');
        $this->assertSame('NO', Order::where('code', 'PV-2610-001')->first()->statuses['comm']);
        $this->assertSame(['text' => null, 'missing' => ['project_name']],
            \App\Support\WhatsappMessages::fill(config('cns.whatsapp.templates.comm.PRODUCTION COMPLETED'), ['project_name' => ' ']));

        // A missing customer number: the status is saved, the draft explains why WhatsApp cannot open.
        $this->saveStatuses('PV-2610-001', ['comm' => 'NO'])->assertOk();
        $d = $this->draftFor('PRODUCTION COMPLETED', ['project' => 'LAKE HOUSE', 'phone' => '']);
        $this->assertNull($d['url']);
        $this->assertStringContainsString('no valid 10-digit mobile number', $d['reason']);
    }

    public function test_missing_values_produce_no_text_and_say_what_is_missing(): void
    {
        $this->create(['receipts' => [], 'installationDate' => null]);
        foreach ([
            'ADV RCVD'      => ['amount', 'No payment receipt'],
            'PART PAY RCVD' => ['amount', 'No payment receipt'],
            'INST SCHD'     => ['installation_date', 'installation date is not set'],
            'INST RESCHD'   => ['installation_date', 'installation date is not set'],
            'FEEDBACK REQ'  => ['feedback_link', 'Google review link is not configured'],
        ] as $value => [$field, $msg]) {
            $this->saveStatuses('PV-2610-001', ['comm' => 'NO'], ['receipts' => [], 'installationDate' => null])->assertOk();
            $d = $this->draftFor($value, ['receipts' => [], 'installationDate' => null]);
            $this->assertNull($d['text'], $value);
            $this->assertNull($d['url'], $value);
            $this->assertSame([$field], $d['missing'], $value);
            $this->assertStringContainsString($msg, $d['reason'], $value);
            // The status itself is still saved.
            $this->assertSame($value, Order::where('code', 'PV-2610-001')->first()->statuses['comm']);
        }
    }

    public function test_setting_the_installation_date_then_returns_the_installation_scheduled_draft(): void
    {
        $this->create(['installationDate' => null]);
        $this->assertSame(['installation_date'], $this->draftFor('INST SCHD', ['installationDate' => null])['missing']);

        $res = $this->withToken($this->token)->postJson('/api/admin/order-management/orders/PV-2610-001/installation-date', ['installationDate' => '2026-12-01'])
            ->assertOk()->assertJsonPath('data.installationDate', '2026-12-01');
        $this->assertStringContainsString('for LAKE HOUSE is scheduled for 01 Dec 2026.', $res->json('whatsapp_drafts.0.text'));

        $this->withToken($this->token)->postJson('/api/admin/order-management/orders/PV-2610-001/installation-date', ['installationDate' => 'soon'])->assertStatus(422);
    }

    public function test_installation_date_is_kept_when_an_older_dashboard_does_not_send_it(): void
    {
        $this->create();
        $payload = $this->order(['statuses' => $this->statuses(['glass' => 'AVAILABLE'])]);
        unset($payload['installationDate']);
        $this->withToken($this->token)->putJson('/api/admin/order-management/orders/PV-2610-001', $payload)->assertOk();
        $this->assertSame('2026-11-15', Order::first()->installation_date->format('Y-m-d'));
    }

    public function test_no_drafts_from_other_statuses_or_unchanged_values(): void
    {
        $this->create();
        // PRODUCTION STATUS no longer opens a draft (PROD STRTD is the single production message).
        foreach (['PRODUCTION STARTED', 'PRODUCTION COMPLETED'] as $v) {
            $this->saveStatuses('PV-2610-001', ['production' => $v])->assertOk()->assertJsonCount(0, 'whatsapp_drafts');
        }
        // None of the other 7 workbook statuses opens a draft.
        foreach (['profile', 'sizeqc', 'glass', 'prodHardware', 'installHardware', 'docs', 'exceptions'] as $k) {
            foreach (config("cns.statuses.$k.options") as $v) {
                $this->saveStatuses('PV-2610-001', [$k => $v])->assertOk()->assertJsonCount(0, 'whatsapp_drafts');
            }
        }
        // NO, PROJECT COMPLETED and legacy YES: no draft.
        foreach (['PROJECT COMPLETED', 'PROJECT ABORT', 'NO', 'YES'] as $v) {
            $this->saveStatuses('PV-2610-001', ['comm' => $v])->assertOk()->assertJsonCount(0, 'whatsapp_drafts');
        }
        // Same value again → no duplicate draft.
        $this->saveStatuses('PV-2610-001', ['comm' => 'QSHARE'])->assertJsonCount(1, 'whatsapp_drafts');
        $this->saveStatuses('PV-2610-001', ['comm' => 'QSHARE'], ['remarks' => 'edited'])->assertJsonCount(0, 'whatsapp_drafts');
        $this->assertSame(['comm'], array_keys(config('cns.whatsapp.templates')));
    }

    public function test_legacy_yes_is_accepted_and_kept_until_changed(): void
    {
        $this->create(['statuses' => $this->statuses(['comm' => 'YES'])]);
        $this->assertSame('YES', Order::first()->statuses['comm']);
        $this->withToken($this->token)->getJson('/api/admin/order-management/data')->assertJsonPath('orders.0.statuses.comm', 'YES');
        $this->saveStatuses('PV-2610-001', ['comm' => 'MAYBE'])->assertStatus(422);
    }

    public function test_invalid_phone_saves_but_explains_no_draft(): void
    {
        foreach (['', '12345', '1234567890'] as $i => $phone) {
            $code = 'PV-2610-00'.($i + 2);
            $this->create(['id' => $code, 'phone' => $phone]);
            $d = $this->draftFor('QSHARE', ['phone' => $phone], $code);
            $this->assertNull($d['url']);
            $this->assertStringContainsString('no valid 10-digit mobile number', $d['reason']);
        }
    }

    public function test_unknown_order_and_non_admin_are_rejected(): void
    {
        $this->saveStatuses('PV-9999-999', ['comm' => 'QSHARE'])->assertNotFound();

        $this->create();
        $partner = User::create(['name' => 'P', 'phone' => '9000000002', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
        $pt = auth('api')->login($partner);
        $this->withToken($pt)->putJson('/api/admin/order-management/orders/PV-2610-001', $this->order(['statuses' => $this->statuses(['comm' => 'QSHARE'])]))->assertStatus(403);
        $this->withToken($pt)->postJson('/api/admin/order-management/orders/PV-2610-001/installation-date', ['installationDate' => '2026-12-01'])->assertStatus(403);
        $this->assertSame('YET TO SHARE', Order::first()->statuses['comm']); // unchanged default
    }

    public function test_test_recipient_overrides_every_customer_number(): void
    {
        config(['cns.whatsapp.test_recipient' => '9000000999']);
        $this->create();
        $d = $this->draftFor('QSHARE');
        $this->assertSame('919000000999', $d['phone']);
        $this->assertTrue($d['test_recipient']);
    }

    public function test_switched_off_column_keeps_its_saved_value(): void
    {
        $this->create();
        $this->saveStatuses('PV-2610-001', ['dispatch' => 'DISPATCHED'])->assertOk();
        $this->saveStatuses('PV-2610-001', ['glass' => 'AVAILABLE'])->assertOk();
        $this->assertSame('DISPATCHED', Order::first()->statuses['dispatch']);
    }

    // ── Demo safeguard ────────────────────────────────────────────────

    public function test_demo_order_drafts_never_use_the_stored_number(): void
    {
        // An order whose code carries the demo prefix (cns.demo_prefix) never gets its stored number as recipient.
        $this->create(['phone' => '9000000106']);
        Order::where('code', 'PV-2610-001')->update(['code' => 'PV-DEMO-006']);
        $res = $this->saveStatuses('PV-DEMO-006', ['comm' => 'MATRL ARIVD'], ['phone' => '9000000106'])->assertOk();
        $d = $res->json('whatsapp_drafts.0');
        $this->assertTrue($d['demo']);
        $this->assertNull($d['phone']);
        $this->assertStringStartsWith('https://wa.me/?text=', $d['url']);
        $this->assertStringNotContainsString('9000000106', $d['url']);
    }

    public function test_every_draft_is_the_approved_text_with_its_own_sign_off_once(): void
    {
        config(['cns.whatsapp.google_review_url' => 'https://g.page/r/CSU2H9tOGNG0EBE/review']);
        $this->create();
        $texts = [];
        foreach (array_keys(config('cns.whatsapp.templates.comm')) as $value) {
            $this->saveStatuses('PV-2610-001', ['comm' => 'NO'])->assertOk();
            $texts[$value] = $this->draftFor($value)['text'];
        }
        $order = Order::with('receipts')->first();
        $texts['statement'] = OrderManagement::statementDraft($order)['text'];
        $texts['reminder'] = OrderManagement::reminderDraft($order)['text'];
        $finance = ['ADV RCVD', 'PART PAY RCVD', 'FULL PAY RCVD', 'statement', 'reminder'];
        // PRODUCTION COMPLETED has its own requested wording and sign-off (2026-11-18), checked exactly.
        $this->assertStringEndsWith("Thank you for choosing Prestige Ventures!\n\nPrestige Ventures - Admin", $texts['PRODUCTION COMPLETED']);
        unset($texts['PRODUCTION COMPLETED']);
        foreach ($texts as $kind => $text) {
            // Exactly the approved sign-off (no extra signature appended any more).
            $this->assertStringEndsWith(in_array($kind, $finance, true) ? self::SIGN_FINANCE : self::SIGN_ADMIN, $text, $kind);
            $this->assertSame(1, substr_count($text, 'Regards,'), $kind);
            $this->assertStringNotContainsString('Customer Support', $text, $kind);
        }
        $this->assertStringContainsString('https://g.page/r/CSU2H9tOGNG0EBE/review', $texts['FEEDBACK REQ']);
        foreach ($texts as $kind => $text) {
            if ($kind !== 'FEEDBACK REQ') {
                $this->assertStringNotContainsString('g.page', $text, $kind); // review link only in the feedback request
            }
        }
    }

}
