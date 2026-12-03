<?php

namespace Tests\Feature;

use App\Models\Billing\BillingDocument;
use App\Models\Billing\BillingDocumentEvent;
use App\Models\User;
use App\Support\BillingDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Invoice & Quotation: saving (no PDF stored), duplicates, validation, GST maths and history (fictional sample values). */
class BillingDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::create(['name' => 'Billing Admin', 'email' => 'billing@example.test', 'phone' => '9000000002', 'password' => 'Correct-Horse-9!', 'role' => 'admin', 'is_active' => 1]);
    }

    private function api(string $method, string $url, array $data = [], ?User $as = null)
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');
        $this->app->forgetInstance('tymon.jwt.auth');

        return $this->withToken(auth('api')->login($as ?? $this->admin))->json($method, '/api/admin'.$url, $data);
    }

    /** A fictional e-Way Bill as read by the page (sample data only; no real customer or document). */
    private function sample(array $over = []): array
    {
        return array_replace_recursive([
            'number' => 'INV-T1', 'date' => '2026-10-01', 'document_type' => 'Tax Invoice', 'eway_bill_no' => '101234567890',
            'eway_bill_date' => '2026-10-01', 'eway_valid_upto' => '2026-10-02', 'supply_type' => 'Outward - Supply',
            'buyer' => ['name' => 'SAMPLE BUILDERS PVT LTD', 'gstin' => '29AAA CS123 4M1Z9', 'address' => "12 Sample Road\nSample Nagar\nBengaluru", 'state' => 'KARNATAKA-560001'],
            'ship_to' => ['name' => 'SAMPLE BUILDERS PVT LTD', 'address' => "12 Sample Road\nSample Nagar\nBengaluru", 'state' => 'KARNATAKA-560001'],
            // The rate is the amount ÷ quantity rounded (300 × 416.668 = 125,000.40 vs 125,000.41): allowed.
            'lines' => [['hsn' => '39252000', 'description' => 'uPVC Sliding Windows', 'quantity' => 300, 'unit' => 'SET', 'rate' => 416.668, 'amount' => 125000.41]],
            'tax' => ['cgst_rate' => 9, 'sgst_rate' => 9, 'igst_rate' => 0, 'cess_amount' => 0, 'other_amount' => 0],
            'transport' => ['mode' => 'Road', 'distance_km' => 40, 'vehicle_no' => 'KA01AB1234', 'from_place' => 'Bengaluru', 'doc_date' => '2026-10-01'],
        ], $over);
    }

    private function extraction(array $flags = []): array
    {
        return ['method' => 'text', 'from_gstin' => '29ABEFP1722H1ZA', 'flags' => $flags,
            'source_totals' => ['taxable' => 125000.41, 'cgst' => 11250.04, 'sgst' => 11250.04, 'igst' => 0, 'cess' => 0, 'other' => 0, 'total' => 147500.49]];
    }

    /** A document read from an e-Way Bill in the browser: only its values, file name and fingerprint are sent. */
    private function upload(array $data, array $extraction, ?string $sha = null, array $extra = [])
    {
        return $this->api('POST', '/billing-documents', [
            'doc_type' => 'invoice', 'data' => $data, 'extraction' => $extraction,
            'source_name' => 'sample-eway-bill.pdf', 'source_sha256' => $sha ?? $this->sha(),
        ] + $extra);
    }

    private function sha(string $seed = 'sample'): string
    {
        return hash('sha256', $seed);
    }

    public function test_gstin_check_character_and_gst_totals(): void
    {
        foreach (['29ABEFP1722H1ZA', '29AAACS1234M1Z9', '29AABCT5678N1ZH', '33AAACS1234M1ZK'] as $g) {
            $this->assertTrue(BillingDocuments::gstinValid($g), $g);
        }
        // One wrong character (as OCR might read it) fails the check character.
        foreach (['29AAACS1234M1ZQ', '29AAACSI234M1Z9', '29ABEFP1722H1Z', 'ABCDEFGHIJKLMNO'] as $g) {
            $this->assertFalse(BillingDocuments::gstinValid($g), $g);
        }
        // Sample: 1,25,000.41 taxable, 9% + 9% → 11,250.04 each, total 1,47,500.49 (exactly the e-Way Bill's totals).
        $t = BillingDocuments::totals(BillingDocuments::normalize($this->sample()));
        $this->assertSame([125000.41, 11250.04, 11250.04, 0.0, 147500.49], [$t['taxable'], $t['cgst'], $t['sgst'], $t['igst'], $t['total']]);
        // Several lines: taxable is the sum; IGST for another state.
        $t = BillingDocuments::totals(['lines' => [['amount' => 10000.00], ['amount' => 25000.50]], 'tax' => ['igst_rate' => 18]]);
        $this->assertSame([35000.5, 6300.09, 41300.59], [$t['taxable'], $t['igst'], $t['total']]);
    }

    /** The invoice prints the e-Way Bill's own GST amounts and round-off, so its total is exactly the e-Way Bill total. */
    public function test_e_way_bill_gst_amounts_and_round_off_give_its_exact_total(): void
    {
        // Fictional: two lines; the e-Way Bill's CGST / SGST (line by line) are 1 paisa above taxable × 9 %, and its
        // total is rounded to the rupee (+0.06).
        $data = $this->sample([
            'number' => 'INV-T9', 'eway_bill_no' => '101234567899',
            'lines' => [
                ['hsn' => '39252000', 'description' => 'uPVC Casement Windows', 'quantity' => 10, 'unit' => 'SET', 'rate' => 1234.567, 'amount' => 12345.67],
                ['hsn' => '39252000', 'description' => 'uPVC Fixed Glass', 'quantity' => 5, 'unit' => 'NOS', 'rate' => 1357.802, 'amount' => 6789.01],
            ],
            'tax' => ['cgst_amount' => 1722.13, 'sgst_amount' => 1722.13, 'igst_amount' => 0, 'round_off' => 0.06],
        ]);
        $src = ['taxable' => 19134.68, 'cgst' => 1722.13, 'sgst' => 1722.13, 'igst' => 0, 'cess' => 0, 'other' => 0, 'total' => 22579.00];
        $calc = BillingDocuments::totals(BillingDocuments::normalize(array_replace_recursive($data, ['tax' => ['cgst_amount' => null, 'sgst_amount' => null, 'igst_amount' => null, 'round_off' => 0]])));
        $this->assertSame([1722.12, 22578.92], [$calc['cgst'], $calc['total']]); // recalculated: 8 paise short

        $doc = $this->upload($data, ['source_totals' => $src] + $this->extraction(), $this->sha('t9'))->assertCreated()->json('data');
        $this->assertSame([], $doc['problems']);
        $doc = $this->api('POST', "/billing-documents/{$doc['id']}/generate")->assertOk()->json('data');
        $this->assertSame([19134.68, 1722.13, 1722.13, 0.06, 22579.0], array_map('floatval', [$doc['totals']['taxable'], $doc['totals']['cgst'], $doc['totals']['sgst'], $doc['totals']['round_off'], $doc['totals']['total']]));
        $this->assertSame(22579.0, (float) BillingDocument::find($doc['id'])->total);

        $put = fn (array $d) => $this->api('PUT', "/billing-documents/{$doc['id']}", ['doc_type' => 'invoice', 'data' => $d, 'extraction' => ['source_totals' => $src] + $this->extraction()]);
        // A GST amount that does not belong to the rate is refused (beyond line rounding).
        $put(array_replace_recursive($data, ['tax' => ['cgst_amount' => 1800, 'sgst_amount' => 1800]]))->assertOk();
        $this->api('POST', "/billing-documents/{$doc['id']}/generate")->assertStatus(422)->assertJsonValidationErrors(['data.tax.cgst_rate', 'data.tax.sgst_rate']);
        // A round-off is under one rupee.
        $put(array_replace_recursive($data, ['tax' => ['round_off' => 1.5]]))->assertStatus(422)->assertJsonValidationErrors('data.tax.round_off');
        // Documents saved before (no e-Way Bill amounts): calculated exactly as before.
        $old = BillingDocuments::totals(['lines' => [['amount' => 19134.68]], 'tax' => ['cgst_rate' => 9, 'sgst_rate' => 9, 'igst_rate' => 0, 'cess_amount' => 0, 'other_amount' => 0]]);
        $this->assertSame([1722.12, 0.0, 22578.92], [$old['cgst'], $old['round_off'], $old['total']]);
    }

    /** Reading an e-Way Bill only asks whether it is already in the history: the check never saves anything. */
    public function test_duplicate_check_after_reading_saves_nothing(): void
    {
        $check = fn (array $b) => $this->api('POST', '/billing-documents/check-duplicate', ['doc_type' => 'invoice'] + $b);
        $check(['source_sha256' => $this->sha(), 'eway_bill_no' => '101234567890'])->assertOk()->assertJsonPath('existing', null);
        $this->assertSame(0, BillingDocument::count());

        $id = $this->upload($this->sample(), $this->extraction())->assertCreated()->json('data.id');
        $check(['source_sha256' => $this->sha()])->assertOk()->assertJsonPath('existing.id', $id)
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, 'This PDF was already uploaded'));
        $check(['source_sha256' => $this->sha('rescan'), 'eway_bill_no' => '101234567890'])->assertOk()->assertJsonPath('existing.id', $id);
        // A quotation may reuse an e-Way Bill number; a different e-Way Bill is not a duplicate.
        $this->api('POST', '/billing-documents/check-duplicate', ['doc_type' => 'quotation', 'eway_bill_no' => '101234567890'])->assertOk()->assertJsonPath('existing', null);
        $check(['source_sha256' => $this->sha('other'), 'eway_bill_no' => '101234567891'])->assertOk()->assertJsonPath('existing', null);
        $check(['source_sha256' => 'not-a-sha'])->assertStatus(422);
        $this->assertSame(1, BillingDocument::count());
    }

    public function test_upload_saves_the_data_without_the_pdf_and_refuses_duplicates(): void
    {
        $doc = $this->upload($this->sample(), $this->extraction())->assertCreated()->json('data');
        $this->assertSame(['invoice', 'INV-T1', 'draft', 'SAMPLE BUILDERS PVT LTD', '29AAACS1234M1Z9', '101234567890', 147500.49, 'sample-eway-bill.pdf'],
            [$doc['doc_type'], $doc['number'], $doc['status'], $doc['customer_name'], $doc['customer_gstin'], $doc['eway_bill_no'], $doc['total'], $doc['source_name']]);
        $this->assertSame([], $doc['problems']);
        // Only the fingerprint is kept: no PDF path, no file on any disk.
        $row = BillingDocument::find($doc['id']);
        $this->assertSame([null, $this->sha()], [$row->source_path, $row->source_sha256]);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertArrayNotHasKey('source_path', $doc);
        $this->assertArrayNotHasKey('has_source', $doc);

        // The same PDF again (same fingerprint): refused with a link to the existing document.
        $this->upload($this->sample(['number' => null]), $this->extraction())->assertStatus(409)->assertJsonPath('existing.id', $doc['id'])
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, 'This PDF was already uploaded'));
        // Another PDF of the same e-Way Bill (a re-scan): refused by its e-Way Bill number.
        $this->upload($this->sample(['number' => null]), $this->extraction(), $this->sha('rescan'))->assertStatus(409)->assertJsonPath('existing.id', $doc['id'])
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'e-Way Bill 101234567890 already exists'));
        // The admin may still keep it as a new document; the same invoice number never.
        $this->upload($this->sample(['number' => null]), $this->extraction(), $this->sha('rescan'), ['allow_duplicate' => true])->assertCreated();
        $this->upload($this->sample(['eway_bill_no' => '101234567891']), $this->extraction(), $this->sha('other'))->assertStatus(422)->assertJsonValidationErrors('data.number');
        // A PDF file sent to the server is refused, never stored; a malformed fingerprint too.
        $this->app['auth']->forgetGuards();
        $this->withToken(auth('api')->login($this->admin))->post('/api/admin/billing-documents', [
            'doc_type' => 'invoice', 'data' => json_encode($this->sample(['number' => 'INV-T2', 'eway_bill_no' => null])), 'extraction' => json_encode($this->extraction()),
            'source' => UploadedFile::fake()->createWithContent('EWAY.pdf', "%PDF-1.4\n%%EOF"),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('source');
        $this->upload($this->sample(['number' => 'INV-T2', 'eway_bill_no' => null]), $this->extraction(), 'not-a-sha')->assertStatus(422)->assertJsonValidationErrors('source_sha256');
        $this->assertSame([], Storage::disk('local')->allFiles());

        // There is no endpoint serving an original.
        $this->api('GET', "/billing-documents/{$doc['id']}/source")->assertNotFound();
        $this->assertSame('created', BillingDocumentEvent::where('billing_document_id', $doc['id'])->value('event'));
    }

    public function test_generation_is_refused_until_every_value_is_present_valid_and_checked(): void
    {
        // Read by OCR with two uncertain values and no customer GSTIN check yet.
        $flags = [
            ['key' => 'buyer.gstin', 'level' => 'uncertain', 'message' => 'GSTIN read by OCR: check it against the scan.', 'resolved' => false],
            ['key' => 'buyer.address', 'level' => 'missing', 'message' => 'The e-Way Bill has no billing address: copied from Ship To.', 'resolved' => false],
            ['key' => 'transport.transporter_name', 'level' => 'info', 'message' => 'No transporter on the e-Way Bill.', 'resolved' => false],
        ];
        $id = $this->upload($this->sample(), ['method' => 'ocr'] + $this->extraction($flags))->assertCreated()->json('data.id');
        $this->api('POST', "/billing-documents/$id/generate")->assertStatus(422)->assertJsonValidationErrors('extraction.flags');

        // Resolving the flags (info flags never block) makes it ready.
        $doc = $this->api('GET', "/billing-documents/$id")->json('data');
        $resolved = array_map(fn ($f) => ['resolved' => true] + $f, $doc['extraction']['flags']);
        $put = fn (array $data, array $flags = null) => $this->api('PUT', "/billing-documents/$id", ['doc_type' => 'invoice', 'data' => $data, 'extraction' => ['flags' => $flags ?? $resolved] + $doc['extraction']]);

        // Invalid values are refused at generation, each with a clear message.
        $put($this->sample(['buyer' => ['gstin' => '29AAACS1234M1ZQ']]))->assertOk();
        $this->api('POST', "/billing-documents/$id/generate")->assertStatus(422)->assertJsonValidationErrors('data.buyer.gstin');
        $put($this->sample(['buyer' => ['gstin' => '33AAACS1234M1ZK']]))->assertOk(); // a valid Tamil Nadu GSTIN with CGST + SGST: refused (inter-state takes IGST)
        $this->api('POST', "/billing-documents/$id/generate")->assertStatus(422);
        $put($this->sample(['tax' => ['cgst_rate' => 9, 'sgst_rate' => 9, 'igst_rate' => 18]]))->assertOk();
        $this->api('POST', "/billing-documents/$id/generate")->assertStatus(422)->assertJsonValidationErrors('data.tax.igst_rate');
        $put($this->sample(['lines' => [['amount' => 150000]]]))->assertOk(); // no longer quantity × rate, and differs from the e-Way Bill
        $this->api('POST', "/billing-documents/$id/generate")->assertStatus(422)->assertJsonValidationErrors(['data.lines.0.amount', 'totals']);
        $put($this->sample(['lines' => [['hsn' => null, 'description' => null]]]))->assertOk();
        $this->api('POST', "/billing-documents/$id/generate")->assertStatus(422)->assertJsonValidationErrors(['data.lines.0.hsn', 'data.lines.0.description']);

        // Back to the sample values: generated, with the server's totals.
        $put($this->sample())->assertOk();
        $doc = $this->api('POST', "/billing-documents/$id/generate")->assertOk()->json('data');
        $this->assertSame(['final', 1, false, 147500.49], [$doc['status'], $doc['generated_count'], $doc['changed_since_generated'], $doc['totals']['total']]);

        // Editing after generating: marked as changed; regenerating records it again.
        $doc = $put($this->sample(['lines' => [['quantity' => 250, 'rate' => 500.012, 'amount' => 125003]]]))->assertOk()->json('data');
        $this->assertTrue($doc['changed_since_generated']);
        // The total now differs from the e-Way Bill: needs confirming.
        $this->api('POST', "/billing-documents/$id/generate")->assertStatus(422)->assertJsonValidationErrors('totals');
        $put($this->sample(['lines' => [['quantity' => 250, 'rate' => 500.012, 'amount' => 125003]]]), [...$resolved, ['key' => 'totals', 'level' => 'uncertain', 'message' => 'Total differs from the e-Way Bill.', 'resolved' => true]])->assertOk();
        $doc = $this->api('POST', "/billing-documents/$id/generate")->assertOk()->json('data');
        $this->assertSame([2, false, 147503.54], [$doc['generated_count'], $doc['changed_since_generated'], $doc['totals']['total']]);
        $this->assertSame('regenerated', $doc['events'][0]['event']); // newest first
        $this->assertTrue(BillingDocumentEvent::where('billing_document_id', $id)->where('event', 'generated')->exists());
        $this->assertTrue(BillingDocumentEvent::where('billing_document_id', $id)->where('event', 'regenerated')->exists());
    }

    public function test_quotations_typed_by_hand_history_search_and_removal(): void
    {
        $q = $this->api('POST', '/billing-documents', ['doc_type' => 'quotation', 'data' => $this->sample(['number' => 'Q-1', 'eway_bill_no' => null, 'lines' => [['hsn' => null]]])])->assertCreated()->json('data');
        // A quotation needs no HSN or e-Way Bill; the same number may exist as an invoice.
        $this->assertSame([], $q['problems']);
        $this->api('POST', "/billing-documents/{$q['id']}/generate")->assertOk();
        $this->api('POST', '/billing-documents', ['doc_type' => 'invoice', 'data' => $this->sample(['number' => 'Q-1'])])->assertCreated();
        $this->api('POST', '/billing-documents', ['doc_type' => 'quotation', 'data' => $this->sample(['number' => 'q-1'])])->assertStatus(422)->assertJsonValidationErrors('data.number');
        $this->api('GET', "/billing-documents/{$q['id']}/source")->assertNotFound();

        // History: both listed, filtered and searchable.
        $this->assertCount(2, $this->api('GET', '/billing-documents')->json('data'));
        $this->assertSame(['quotation'], array_column($this->api('GET', '/billing-documents?type=quotation')->json('data'), 'doc_type'));
        $this->assertCount(2, $this->api('GET', '/billing-documents?q=sample')->json('data'));
        $this->assertCount(0, $this->api('GET', '/billing-documents?q=nobody')->json('data'));

        // Removed: gone from the list, kept (soft delete) with its history.
        $this->api('DELETE', "/billing-documents/{$q['id']}", ['reason' => 'Test'])->assertOk();
        $this->assertCount(1, $this->api('GET', '/billing-documents')->json('data'));
        $this->assertSoftDeleted('billing_documents', ['id' => $q['id']]);
        $this->assertTrue(BillingDocumentEvent::where('billing_document_id', $q['id'])->where('event', 'removed')->exists());

        // Bad input is refused on save.
        $this->api('POST', '/billing-documents', ['doc_type' => 'receipt', 'data' => $this->sample()])->assertStatus(422)->assertJsonValidationErrors('doc_type');
        $this->api('POST', '/billing-documents', ['doc_type' => 'invoice', 'data' => $this->sample(['number' => 'I 91 <b>', 'eway_bill_no' => '1234', 'tax' => ['cgst_rate' => 7]])])
            ->assertStatus(422)->assertJsonValidationErrors(['data.number', 'data.eway_bill_no', 'data.tax.cgst_rate']);
    }

    public function test_only_admins_can_use_invoices(): void
    {
        $this->getJson('/api/admin/billing-documents')->assertUnauthorized();
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@example.test', 'phone' => '9000000003', 'password' => 'Correct-Horse-9!', 'role' => 'partner', 'is_active' => 1]);
        $this->api('GET', '/billing-documents', [], $staff)->assertForbidden();
    }
}
