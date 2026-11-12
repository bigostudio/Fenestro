<?php

namespace Tests\Feature;

use App\Models\OrderManagement\Order;
use App\Models\OrderManagement\OrderReceipt;
use App\Models\User;
use App\Support\OrderManagement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Written Off workflow (2026-11-12): Receivables → Write Off waives the remaining balance
 * (financial status only). The project stays in Receivables at ₹0 collectible until it is
 * completed, then moves to the Archive as WRITTEN OFF. Never a payment; GST unchanged.
 */
class WriteOffWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cns.whatsapp.test_recipient' => null]);
        $this->admin = User::create(['name' => 'Accounts Admin', 'email' => 'a@example.test', 'phone' => '9000000001', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
    }

    private function api(string $method, string $url, array $data = [], ?User $as = null)
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');

        return $this->withToken(auth('api')->login($as ?? $this->admin))->json($method, '/api/admin'.$url, $data);
    }

    /** ₹1,00,000 project (100 SFT × ₹1,000, GST as given) with the payments given; ongoing (QSHARE) unless a comm status is given. */
    private function project(string $code, array $paid = [70000], float $tax = 0, string $comm = 'QSHARE'): Order
    {
        $defaults = [];
        foreach (OrderManagement::statuses() as $key => $s) {
            $defaults[$key] = $s['default'];
        }
        $o = Order::create([
            'code' => $code, 'customer' => "Customer $code", 'project' => "Project $code", 'confirmed' => now()->toDateString(),
            'sft' => 100, 'rate' => 1000, 'tax' => $tax, 'written_off' => 'No',
            'statuses' => OrderManagement::normaliseStatuses(array_merge($defaults, ['comm' => $comm])),
            'completed_at' => OrderManagement::isCompletionValue($comm) ? now() : null,
        ]);
        foreach (array_values($paid) as $i => $amount) {
            $o->receipts()->create(['date' => now()->toDateString(), 'amount' => $amount, 'kind' => 'payment', 'notes' => 'PAY '.($i + 1), 'position' => $i]);
        }

        return $o->fresh('receipts');
    }

    private function writeOff(string $code, float $expected, ?User $as = null)
    {
        return $this->api('POST', "/order-management/orders/$code/write-off", ['expectedOutstanding' => $expected, 'confirm' => true], $as);
    }

    /** Mark completed through the existing order save (the same PUT the dashboard uses). */
    private function complete(string $code)
    {
        $body = Order::with('receipts')->where('code', $code)->firstOrFail()->toDashboard();
        $body['statuses']['comm'] = 'PROJECT COMPLETED';

        return $this->api('PUT', "/order-management/orders/$code", $body)->assertOk();
    }

    private function receivables(): \Illuminate\Support\Collection
    {
        return collect($this->api('GET', '/order-management/receivables')->assertOk()->json('data'))->keyBy('id');
    }

    private function archive(): \Illuminate\Support\Collection
    {
        return collect($this->api('GET', '/order-management/archive')->assertOk()->json('data'))->keyBy('order.id');
    }

    // 1–8: ongoing project written off; amounts; stays in Receivables at ₹0 collectible.
    public function test_ongoing_project_is_written_off_without_touching_payments_or_project_status(): void
    {
        $o = $this->project('PV-2611-001');
        $receiptsBefore = OrderReceipt::orderBy('id')->get(['id', 'order_id', 'date', 'amount', 'kind', 'notes', 'ref', 'position'])->toArray();
        $row = $this->receivables()['PV-2611-001'];
        $this->assertTrue($row['can_write_off']);
        $this->assertEquals(30000, $row['outstanding']);

        $res = $this->writeOff('PV-2611-001', 30000)->assertOk();
        $this->assertStringContainsString('stays in Receivables', $res->json('message'));

        $d = $res->json('data');
        $this->assertSame([100000.0, 70000.0, 30000.0, 0.0], [(float) $d['invoice'], (float) $d['received'], (float) $d['written_off_amount'], (float) $d['outstanding']]);
        $this->assertSame('WRITTEN OFF', $d['payment_status']);
        $this->assertTrue($d['written_off']);
        $this->assertFalse($d['completed']);
        $this->assertFalse($d['archived']);
        $this->assertFalse($d['collectible']);
        $this->assertFalse($d['can_write_off']);
        $this->assertSame('Accounts Admin', $d['written_off_by']);
        $this->assertNotNull($d['written_off_at']);
        $this->assertEquals(30000, $d['written_off_recorded']);

        // Stored audit record; project status, invoice fields and payments unchanged; no receipt created.
        $o->refresh();
        $this->assertSame(['Yes', 30000.0, $this->admin->id], [$o->written_off, $o->written_off_amount, $o->written_off_by]);
        $this->assertSame('QSHARE', $o->statuses['comm']);
        $this->assertSame([100.0, 1000.0, 0.0], [$o->sft, $o->rate, $o->tax]);
        $this->assertSame($receiptsBefore, OrderReceipt::orderBy('id')->get(['id', 'order_id', 'date', 'amount', 'kind', 'notes', 'ref', 'position'])->toArray());
        $this->assertEquals(70000, $o->receivedAmount());

        // Still listed in Receivables, at ₹0, and not in the collectible total.
        $res = $this->api('GET', '/order-management/receivables')->assertOk();
        $this->assertSame(['PV-2611-001'], collect($res->json('data'))->pluck('id')->all());
        $this->assertEquals(0, $res->json('total'));
        $this->assertEquals(30000, $res->json('written_off_total'));
        $this->assertSame([], $this->archive()->keys()->all());

        // Statement: invoice, payment, then a dated "Balance written off" adjustment to ₹0 (no payment row for it).
        $ledger = $this->api('POST', '/order-management/receivables/statements', ['ids' => ['PV-2611-001']])->assertOk()->json('statements.0.ledger');
        $this->assertSame(['Invoice', 'Advance received', 'Adjustment'], array_column($ledger, 'transaction'));
        $this->assertEquals([-30000, null, 0], [end($ledger)['amount'], end($ledger)['payment'], end($ledger)['balance']]);
        $this->assertSame(now('Asia/Kolkata')->toDateString(), end($ledger)['date']);

        // No reminder for a written-off project.
        $rem = $this->api('POST', '/order-management/receivables/reminders', ['ids' => ['PV-2611-001']])->assertOk()->json('reminders.0');
        $this->assertNull($rem['text']);
    }

    // 9–10: completed later through the normal workflow → Archive, category WRITTEN OFF, not fully paid.
    public function test_written_off_project_moves_to_archive_as_written_off_once_completed(): void
    {
        $this->project('PV-2611-001');
        $this->writeOff('PV-2611-001', 30000)->assertOk();
        $this->complete('PV-2611-001');

        $this->assertArrayNotHasKey('PV-2611-001', $this->receivables()->all());
        $a = $this->archive()['PV-2611-001']['summary'];
        $this->assertSame('WRITTEN OFF', $a['archive_category']);
        $this->assertSame('WRITTEN OFF', $a['payment_status']);
        $this->assertNotSame('FULLY PAID', $a['payment_status']);
        $this->assertSame([100000.0, 70000.0, 30000.0, 0.0], [(float) $a['invoice'], (float) $a['received'], (float) $a['written_off_amount'], (float) $a['outstanding']]);
        $this->assertNotNull($a['completed_at']);
        $this->assertNotNull($a['written_off_at']);

        $report = $this->api('GET', '/reports/archive')->assertOk()->json();
        $row = collect($report['sections'][0]['rows'])->firstWhere('id', 'PV-2611-001');
        $this->assertSame('Completed – written off', $row['outcome']);
        $this->assertEquals([30000, 0], [$row['written_off'], $row['write_off']]);
        $stats = collect($report['summary'])->pluck('value', 'label');
        $this->assertSame([0, 1], [$stats['Completed – fully paid'], $stats['Completed – written off']]);
    }

    // Completed project with money due written off → straight to the Archive (it is already completed).
    public function test_completed_project_with_money_due_goes_to_archive_when_written_off(): void
    {
        $this->project('PV-2611-001', [70000], 0, 'PROJECT COMPLETED');
        $this->assertArrayHasKey('PV-2611-001', $this->receivables()->all());
        $res = $this->writeOff('PV-2611-001', 30000)->assertOk();
        $this->assertStringContainsString('moved to the Archive', $res->json('message'));
        $this->assertSame('WRITTEN OFF', $this->archive()['PV-2611-001']['summary']['archive_category']);
    }

    // 11: fully paid project archiving unchanged.
    public function test_fully_paid_completed_project_still_archives_as_completed(): void
    {
        $this->project('PV-2611-002', [100000]);
        $this->assertArrayNotHasKey('PV-2611-002', $this->receivables()->all());
        $this->complete('PV-2611-002');
        $a = $this->archive()['PV-2611-002']['summary'];
        $this->assertSame(['COMPLETED', 'FULLY PAID', 0.0], [$a['archive_category'], $a['payment_status'], (float) $a['written_off_amount']]);
    }

    // 12: Project Abort unchanged, and never confused with a write-off.
    public function test_project_abort_still_works_and_cannot_be_written_off(): void
    {
        $this->project('PV-2611-003');
        $this->api('POST', '/order-management/orders/PV-2611-003/abort', ['refundAmount' => 0, 'requestId' => 'abort-req-0001', 'confirm' => true])->assertOk();
        $a = $this->archive()['PV-2611-003']['summary'];
        $this->assertSame(['ABORTED', false, 30000.0, 0.0], [$a['archive_category'], $a['written_off'], (float) $a['abort_write_off'], (float) $a['written_off_amount']]);
        $this->writeOff('PV-2611-003', 0)->assertStatus(422);
        $this->assertSame('No', Order::where('code', 'PV-2611-003')->value('written_off'));
    }

    // ── Order form: Written Off? dropdown (2026-11-12) ──

    private function formBody(array $over = []): array
    {
        $defaults = [];
        foreach (OrderManagement::statuses() as $key => $s) {
            $defaults[$key] = $s['default'];
        }

        return array_merge([
            'id' => 'PV-2611-010', 'customer' => 'FORM CUSTOMER', 'project' => 'FORM PROJECT', 'phone' => '9000000010',
            'confirmed' => now()->toDateString(), 'sft' => 210, 'rate' => 400, 'tax' => 9, // 84,000 + 9% GST = 91,560
            'receipts' => [['date' => now()->toDateString(), 'amount' => 41560, 'notes' => 'ADV']],
            'writtenOff' => 'No', 'remarks' => '', 'statuses' => array_merge($defaults, ['comm' => 'QSHARE']), 'completedAt' => null,
        ], $over);
    }

    public function test_form_create_with_written_off_no_is_a_normal_receivable(): void
    {
        $this->api('POST', '/order-management/orders', $this->formBody())->assertCreated()->assertJsonMissingPath('write_off');
        $r = $this->receivables()['PV-2611-010'];
        $this->assertSame([false, 50000.0, 'ADVANCE RECEIVED', true], [$r['written_off'], (float) $r['outstanding'], $r['payment_status'], $r['collectible']]);
    }

    public function test_form_create_with_written_off_yes_writes_off_the_balance_in_the_same_save(): void
    {
        // Unconfirmed: refused, nothing created.
        $this->api('POST', '/order-management/orders', $this->formBody(['writtenOff' => 'Yes']))->assertStatus(422)->assertJsonValidationErrors('writtenOff');
        $this->assertSame(0, Order::count());

        $res = $this->api('POST', '/order-management/orders', $this->formBody(['writtenOff' => 'Yes', 'writeOffConfirm' => true, 'writeOffExpected' => 50000]))->assertCreated();
        $this->assertSame('Yes', $res->json('data.writtenOff'));
        $this->assertEquals(50000, $res->json('write_off.amount'));
        $this->assertStringContainsString('stays in Receivables', $res->json('write_off.message'));

        $o = Order::with('receipts')->where('code', 'PV-2611-010')->first();
        $this->assertSame(['Yes', 50000.0, $this->admin->id], [$o->written_off, $o->written_off_amount, $o->written_off_by]);
        $this->assertSame([[41560.0, 'payment']], $o->receipts->map(fn ($r) => [(float) $r->amount, $r->kind])->all()); // no receipt for the waived amount
        $this->assertSame('QSHARE', $o->statuses['comm']);                                                                // not completed

        $r = $this->receivables()['PV-2611-010'];
        $this->assertSame([91560.0, 41560.0, 50000.0, 0.0, 'WRITTEN OFF'], [(float) $r['invoice'], (float) $r['received'], (float) $r['written_off_amount'], (float) $r['outstanding'], $r['payment_status']]);
        $this->assertSame([84000.0, 9.0], [(float) $r['taxable'], (float) $r['tax']]); // GST figures unchanged

        // Completed later through the normal save → Archive, Written Off (not fully paid).
        $this->complete('PV-2611-010');
        $this->assertArrayNotHasKey('PV-2611-010', $this->receivables()->all());
        $a = $this->archive()['PV-2611-010']['summary'];
        $this->assertSame(['WRITTEN OFF', 'WRITTEN OFF', 50000.0], [$a['archive_category'], $a['payment_status'], (float) $a['written_off_amount']]);
    }

    public function test_form_edit_no_to_yes_writes_off_once_and_yes_cannot_be_reversed(): void
    {
        $this->project('PV-2611-001'); // ₹1,00,000, ₹70,000 received
        $body = Order::with('receipts')->where('code', 'PV-2611-001')->first()->toDashboard();

        // Stale amount (the form showed a different balance): the whole save is rolled back.
        $this->api('PUT', '/order-management/orders/PV-2611-001', ['writtenOff' => 'Yes', 'writeOffConfirm' => true, 'writeOffExpected' => 25000, 'remarks' => 'CHANGED'] + $body)->assertStatus(409);
        $this->assertSame(['No', null], [Order::where('code', 'PV-2611-001')->value('written_off'), Order::where('code', 'PV-2611-001')->value('remarks') ?: null]);

        // Same save also records another payment: the write-off is the balance after this save.
        $body['receipts'][] = ['date' => now()->toDateString(), 'amount' => 10000, 'kind' => 'payment', 'notes' => 'P2'];
        $res = $this->api('PUT', '/order-management/orders/PV-2611-001', ['writtenOff' => 'Yes', 'writeOffConfirm' => true, 'writeOffExpected' => 20000] + $body)->assertOk();
        $this->assertEquals(20000, $res->json('write_off.amount'));
        $o = Order::with('receipts')->where('code', 'PV-2611-001')->first();
        $this->assertSame([80000.0, 20000.0, 0.0, 2], [$o->receivedAmount(), $o->writtenOffAmount(), $o->outstanding(), $o->receipts->count()]);
        $at = $o->written_off_at;

        // Saving again with Yes (already written off): nothing new is written off.
        $body = $o->toDashboard();
        $this->api('PUT', '/order-management/orders/PV-2611-001', ['writeOffConfirm' => true, 'writeOffExpected' => 20000] + $body)->assertOk()->assertJsonMissingPath('write_off');
        $this->assertEquals($at, Order::where('code', 'PV-2611-001')->first()->written_off_at);

        // Yes → No is refused; the write-off stays.
        $this->api('PUT', '/order-management/orders/PV-2611-001', ['writtenOff' => 'No'] + $body)->assertStatus(422)->assertJsonValidationErrors('writtenOff');
        $this->assertSame([0.0, 'Yes'], [Order::with('receipts')->where('code', 'PV-2611-001')->first()->outstanding(), Order::where('code', 'PV-2611-001')->value('written_off')]);
    }

    public function test_form_yes_is_refused_for_fully_paid_or_aborted_projects(): void
    {
        $this->project('PV-2611-002', [100000]);
        $body = Order::with('receipts')->where('code', 'PV-2611-002')->first()->toDashboard();
        $this->api('PUT', '/order-management/orders/PV-2611-002', ['writtenOff' => 'Yes', 'writeOffConfirm' => true, 'writeOffExpected' => 0] + $body)->assertStatus(422)->assertJsonValidationErrors('writtenOff');

        $this->project('PV-2611-003');
        $this->api('POST', '/order-management/orders/PV-2611-003/abort', ['refundAmount' => 0, 'requestId' => 'abort-req-0002', 'confirm' => true])->assertOk();
        $body = Order::with('receipts')->where('code', 'PV-2611-003')->first()->toDashboard();
        $this->api('PUT', '/order-management/orders/PV-2611-003', ['writtenOff' => 'Yes', 'writeOffConfirm' => true, 'writeOffExpected' => 30000] + $body)->assertStatus(422);
        $this->assertSame(0, Order::where('written_off', 'Yes')->count());
    }

    // 13: only admins; an unconfirmed Yes or any Yes → No from the form is refused.
    public function test_only_admins_can_write_off_and_the_order_form_cannot_change_it(): void
    {
        $this->project('PV-2611-001');
        $partner = User::create(['name' => 'P', 'email' => 'p@example.test', 'phone' => '9000000002', 'password' => 'Correct-Horse-9!', 'role' => 'referral_partner', 'is_active' => 1]);
        $this->writeOff('PV-2611-001', 30000, $partner)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->flushHeaders()->postJson('/api/admin/order-management/orders/PV-2611-001/write-off', ['expectedOutstanding' => 30000, 'confirm' => true])->assertUnauthorized();

        $body = Order::with('receipts')->where('code', 'PV-2611-001')->first()->toDashboard();
        $this->api('PUT', '/order-management/orders/PV-2611-001', ['writtenOff' => 'Yes'] + $body)->assertStatus(422)->assertJsonValidationErrors('writtenOff');
        $this->assertSame('No', Order::where('code', 'PV-2611-001')->value('written_off'));

        $this->writeOff('PV-2611-001', 30000)->assertOk();
        $body = Order::with('receipts')->where('code', 'PV-2611-001')->first()->toDashboard();
        $this->api('PUT', '/order-management/orders/PV-2611-001', ['writtenOff' => 'No'] + $body)->assertStatus(422);
        $this->api('PUT', '/order-management/orders/PV-2611-001', $body)->assertOk(); // other edits keep the write-off and its audit record
        $o = Order::where('code', 'PV-2611-001')->first();
        $this->assertSame(['Yes', 30000.0], [$o->written_off, $o->written_off_amount]);
    }

    // 14: duplicates, unconfirmed and stale amounts are refused without changes.
    public function test_duplicate_unconfirmed_and_stale_write_offs_are_rejected(): void
    {
        $this->project('PV-2611-001');
        $this->api('POST', '/order-management/orders/PV-2611-001/write-off', ['expectedOutstanding' => 30000])->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->writeOff('PV-2611-001', 25000)->assertStatus(409); // a payment changed the balance since the dialog opened
        $this->assertSame('No', Order::where('code', 'PV-2611-001')->value('written_off'));

        $this->writeOff('PV-2611-001', 30000)->assertOk();
        $first = Order::where('code', 'PV-2611-001')->first(['written_off_at', 'written_off_amount']);
        $this->writeOff('PV-2611-001', 30000)->assertStatus(409)->assertJsonPath('data.written_off', true);
        $this->assertEquals($first->toArray(), Order::where('code', 'PV-2611-001')->first(['written_off_at', 'written_off_amount'])->toArray());

        $this->project('PV-2611-002', [100000]);
        $this->writeOff('PV-2611-002', 0)->assertStatus(422); // nothing outstanding
        $this->writeOff('PV-9999-999', 1)->assertNotFound();
    }

    // 8 + 15: CNS Dashboard and Command Center count only collectible money; no double counting after archiving.
    public function test_cns_and_reports_never_count_written_off_amounts_as_due_or_received(): void
    {
        $this->project('PV-2611-001');                 // will be written off (ongoing)
        $this->project('PV-2611-002', [40000]);        // ongoing, ₹60,000 due
        $this->writeOff('PV-2611-001', 30000)->assertOk();

        $cns = $this->api('GET', '/order-management/cns-dashboard')->assertOk()->json('data.receivables') ?? $this->api('GET', '/order-management/cns-dashboard')->json('receivables');
        $this->assertSame(['count' => 1, 'outstanding' => 60000], ['count' => $cns['orange']['count'], 'outstanding' => (int) $cns['orange']['outstanding']]);
        $this->assertSame(1, $cns['total']);

        $rcv = $this->api('GET', '/reports/receivables')->assertOk()->json();
        $s = collect($rcv['summary'])->pluck('value', 'label');
        $this->assertEquals([1, 60000, 110000, 1, 30000], [$s['Projects with money due'], $s['Total outstanding'], $s['Received'], $s['Written off – in progress'], $s['Amount written off']]);

        $cc = collect($this->api('GET', '/reports/command-center')->assertOk()->json('sections'))->firstWhere('title', 'Outstanding receivables');
        $this->assertSame(['PV-2611-002'], array_column($cc['rows'], 'id'));

        // After completion: in the Archive only (once), never in Receivables or CNS.
        $this->complete('PV-2611-001');
        $this->assertSame(['PV-2611-002'], $this->receivables()->keys()->all());
        $this->assertSame(['PV-2611-001'], $this->archive()->keys()->all());
        $cns = $this->api('GET', '/order-management/cns-dashboard')->assertOk()->json('data.receivables') ?? $this->api('GET', '/order-management/cns-dashboard')->json('receivables');
        $this->assertSame([0, 1], [$cns['red']['count'], $cns['orange']['count']]);
    }

    // 16: GST and invoice maths unchanged by a write-off.
    public function test_gst_figures_are_unchanged_by_a_write_off(): void
    {
        $o = $this->project('PV-2611-004', [50000], 18); // invoice 1,00,000 + 18% = 1,18,000
        $r0 = $this->receivables()['PV-2611-004']; $before = [$o->invoiceAmount(), (float) $r0['taxable'], (float) $r0['tax']];
        $this->writeOff('PV-2611-004', 68000)->assertOk();
        $d = $this->receivables()['PV-2611-004'];
        $this->assertSame([118000.0, 100000.0, 18.0], $before);
        $this->assertSame($before, [(float) $d['invoice'], (float) $d['taxable'], (float) $d['tax']]);
        $this->assertSame([50000.0, 68000.0, 0.0], [(float) $d['received'], (float) $d['written_off_amount'], (float) $d['outstanding']]);
        $this->assertSame('100 SFT x Rs. 1,000.00 + 18% GST', $this->api('POST', '/order-management/receivables/statements', ['ids' => ['PV-2611-004']])->json('statements.0.ledger.0.details'));
    }
}
