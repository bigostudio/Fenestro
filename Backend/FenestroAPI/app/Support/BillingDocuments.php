<?php

namespace App\Support;

use App\Models\Billing\BillingDocument;
use App\Models\Billing\BillingDocumentEvent;
use App\Models\User;

/**
 * Invoice & Quotation rules — the one place they live (2026-11-20). The page shows a preview with the same maths,
 * but the totals saved and printed are always the ones calculated here.
 *
 *  Line amount   = the e-Way Bill's taxable value as read (the rate shown is amount ÷ quantity), or quantity × rate
 *                  when an admin types them; a line may differ from quantity × rate only by the rounding of the rate.
 *  Taxable       = Σ line amounts.
 *  CGST / SGST   = Taxable × rate % (intra-state, equal rates) — or IGST = Taxable × rate % (inter-state); never both.
 *                  From an e-Way Bill its own GST amounts are kept (2026-11-24), so the invoice prints exactly the same
 *                  figures; they must agree with the rate within ₹1 (line-by-line rounding).
 *  Total         = Taxable + CGST + SGST + IGST + Cess + Other charges + Round off (the e-Way Bill's, under ₹1),
 *                  each rounded to paise.
 *
 * A document is only generated ("final") when every required field is present and valid and every flag raised while
 * reading the e-Way Bill (missing / uncertain values, totals that differ from the e-Way Bill) has been resolved.
 */
final class BillingDocuments
{
    private const NO_HTML = 'not_regex:/[<>]/';

    /** GSTIN: 2-digit state + PAN (5 letters, 4 digits, letter) + entity + Z + check character. */
    public static function gstinValid(?string $g): bool
    {
        $g = strtoupper((string) $g);
        if (! preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $g)) {
            return false;
        }
        $chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $sum = 0;
        for ($i = 0; $i < 14; $i++) {
            $p = strpos($chars, $g[$i]) * ($i % 2 === 0 ? 1 : 2);
            $sum += intdiv($p, 36) + $p % 36;
        }

        return $chars[(36 - $sum % 36) % 36] === $g[14];
    }

    /** Validation for saving (drafts may be incomplete; generating checks everything — see problems()). */
    public static function rules(): array
    {
        $str = fn (int $max) => ['nullable', 'string', 'max:'.$max, self::NO_HTML];
        $num = fn (float $max) => ['nullable', 'numeric', 'min:0', 'max:'.$max];

        return [
            'doc_type' => ['required', 'in:'.implode(',', BillingDocument::TYPES)],
            'data' => ['required', 'array'],
            'data.number' => ['nullable', 'string', 'regex:'.config('billing.number_pattern')],
            'data.date' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'data.document_type' => $str(40),
            'data.eway_bill_no' => ['nullable', 'regex:/^\d{12}$/'],
            'data.eway_bill_date' => ['nullable', 'date_format:Y-m-d'],
            'data.eway_valid_upto' => ['nullable', 'date_format:Y-m-d'],
            'data.supply_type' => $str(60),
            'data.buyer' => ['nullable', 'array'],
            'data.buyer.name' => $str(150),
            'data.buyer.gstin' => ['nullable', 'string', 'max:20'], // may be typed with spaces ("29AAA CS123 4M1Z9"); stored without
            'data.buyer.address' => $str(500),
            'data.buyer.state' => $str(60),
            'data.ship_to' => ['nullable', 'array'],
            'data.ship_to.name' => $str(150),
            'data.ship_to.address' => $str(500),
            'data.ship_to.state' => $str(60),
            'data.lines' => ['nullable', 'array', 'max:'.config('billing.max_lines')],
            'data.lines.*.hsn' => ['nullable', 'regex:/^\d{4,8}$/'],
            'data.lines.*.description' => $str(200),
            'data.lines.*.transporter_description' => $str(200),
            'data.lines.*.quantity' => $num(1e9),
            'data.lines.*.unit' => $str(12),
            'data.lines.*.rate' => $num(1e9),
            'data.lines.*.amount' => $num(1e11),
            'data.tax' => ['nullable', 'array'],
            'data.tax.cgst_rate' => ['nullable', 'numeric', 'in:'.implode(',', config('billing.gst_rates'))],
            'data.tax.sgst_rate' => ['nullable', 'numeric', 'in:'.implode(',', config('billing.gst_rates'))],
            'data.tax.igst_rate' => ['nullable', 'numeric', 'in:'.implode(',', config('billing.igst_rates'))],
            'data.tax.cess_amount' => $num(1e10),
            'data.tax.other_amount' => $num(1e10),
            'data.tax.cgst_amount' => $num(1e10),
            'data.tax.sgst_amount' => $num(1e10),
            'data.tax.igst_amount' => $num(1e10),
            'data.tax.round_off' => ['nullable', 'numeric', 'between:-0.99,0.99'],
            'data.transport' => ['nullable', 'array'],
            'data.transport.mode' => $str(20),
            'data.transport.distance_km' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'data.transport.transporter_id' => $str(20),
            'data.transport.transporter_name' => $str(120),
            'data.transport.doc_no' => $str(40),
            'data.transport.doc_date' => ['nullable', 'date_format:Y-m-d'],
            'data.transport.vehicle_no' => ['nullable', 'string', 'max:15', 'regex:/^[A-Za-z0-9 ]*$/'],
            'data.transport.from_place' => $str(60),
            'data.notes' => $str(300),
            'extraction' => ['nullable', 'array'],
            'extraction.method' => ['nullable', 'in:text,ocr,manual'],
            'extraction.ocr_confidence' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'extraction.from_gstin' => ['nullable', 'string', 'max:20'], // as read (information only)
            'extraction.from_name' => ['nullable', 'string', 'max:150', self::NO_HTML], // as read (information only)
            'extraction.source_totals' => ['nullable', 'array'],
            'extraction.source_totals.*' => ['nullable', 'numeric', 'min:0', 'max:1e11'],
            'extraction.flags' => ['nullable', 'array', 'max:100'],
            'extraction.flags.*.key' => ['required', 'string', 'max:60'],
            'extraction.flags.*.level' => ['required', 'in:missing,uncertain,info'],
            'extraction.flags.*.message' => ['required', 'string', 'max:300', self::NO_HTML],
            'extraction.flags.*.resolved' => ['required', 'boolean'],
        ];
    }

    /** Trimmed, upper-cased where it should be, numbers as numbers; unknown keys dropped. */
    public static function normalize(array $d): array
    {
        $s = fn ($v) => ($v = trim((string) $v)) === '' ? null : $v;
        $n = fn ($v) => $v === null || $v === '' ? null : round((float) $v, 4);
        $gst = fn ($v) => $v === null || $v === '' ? null : round((float) $v, 2);
        $party = fn (?array $p) => [
            'name' => $s($p['name'] ?? null), 'address' => $s($p['address'] ?? null), 'state' => $s($p['state'] ?? null),
        ];
        $buyer = $party($d['buyer'] ?? []) + ['gstin' => ($g = strtoupper(preg_replace('/\s+/', '', (string) ($d['buyer']['gstin'] ?? '')))) === '' ? null : $g];
        $t = $d['transport'] ?? [];

        return [
            'number' => $s($d['number'] ?? null),
            'date' => $s($d['date'] ?? null),
            'document_type' => $s($d['document_type'] ?? null),
            'eway_bill_no' => $s(preg_replace('/\s+/', '', (string) ($d['eway_bill_no'] ?? ''))),
            'eway_bill_date' => $s($d['eway_bill_date'] ?? null),
            'eway_valid_upto' => $s($d['eway_valid_upto'] ?? null),
            'supply_type' => $s($d['supply_type'] ?? null),
            'buyer' => $buyer,
            'ship_to' => $party($d['ship_to'] ?? []),
            'lines' => array_values(array_map(fn ($l) => [
                'hsn' => $s($l['hsn'] ?? null), 'description' => $s($l['description'] ?? null),
                'transporter_description' => $s($l['transporter_description'] ?? null),
                'quantity' => $n($l['quantity'] ?? null), 'unit' => $s(strtoupper((string) ($l['unit'] ?? ''))),
                'rate' => $n($l['rate'] ?? null), 'amount' => $n($l['amount'] ?? null) === null ? null : round((float) $l['amount'], 2),
            ], $d['lines'] ?? [])),
            'tax' => [
                'cgst_rate' => (float) ($d['tax']['cgst_rate'] ?? 0), 'sgst_rate' => (float) ($d['tax']['sgst_rate'] ?? 0),
                'igst_rate' => (float) ($d['tax']['igst_rate'] ?? 0),
                'cess_amount' => round((float) ($d['tax']['cess_amount'] ?? 0), 2), 'other_amount' => round((float) ($d['tax']['other_amount'] ?? 0), 2),
                // The e-Way Bill's own GST amounts (null = calculated) and its round-off.
                'cgst_amount' => $gst($d['tax']['cgst_amount'] ?? null), 'sgst_amount' => $gst($d['tax']['sgst_amount'] ?? null),
                'igst_amount' => $gst($d['tax']['igst_amount'] ?? null), 'round_off' => round((float) ($d['tax']['round_off'] ?? 0), 2),
            ],
            'transport' => [
                'mode' => $s($t['mode'] ?? null), 'distance_km' => isset($t['distance_km']) && $t['distance_km'] !== '' ? (int) $t['distance_km'] : null,
                'transporter_id' => $s($t['transporter_id'] ?? null), 'transporter_name' => $s($t['transporter_name'] ?? null),
                'doc_no' => $s($t['doc_no'] ?? null), 'doc_date' => $s($t['doc_date'] ?? null),
                'vehicle_no' => $s(strtoupper(preg_replace('/\s+/', '', (string) ($t['vehicle_no'] ?? '')))), 'from_place' => $s($t['from_place'] ?? null),
            ],
            'notes' => $s($d['notes'] ?? null),
        ];
    }

    private static function money(float $v): float
    {
        return round($v + 1e-9, 2);
    }

    /** @return array{taxable: float, cgst: float, sgst: float, igst: float, cess: float, other: float, total: float} */
    public static function totals(array $d): array
    {
        $taxable = self::money(array_sum(array_map(fn ($l) => (float) ($l['amount'] ?? 0), $d['lines'] ?? [])));
        $tax = $d['tax'] ?? [];
        // The e-Way Bill's own GST amount when it was kept (checked against the rate in problems()), else taxable × rate.
        $gst = fn (string $k) => isset($tax[$k.'_amount']) && $tax[$k.'_amount'] !== null
            ? self::money((float) $tax[$k.'_amount'])
            : self::money($taxable * (float) ($tax[$k.'_rate'] ?? 0) / 100);
        $cgst = $gst('cgst');
        $sgst = $gst('sgst');
        $igst = $gst('igst');
        $cess = self::money((float) ($tax['cess_amount'] ?? 0));
        $other = self::money((float) ($tax['other_amount'] ?? 0));
        $round_off = self::money((float) ($tax['round_off'] ?? 0));

        return compact('taxable', 'cgst', 'sgst', 'igst', 'cess', 'other', 'round_off')
            + ['total' => self::money($taxable + $cgst + $sgst + $igst + $cess + $other + $round_off)];
    }

    /** Largest difference allowed between an e-Way Bill GST amount and taxable × rate (line-by-line rounding). */
    public const GST_TOLERANCE = 1.0;

    /**
     * Everything that stops a document from being generated, as field => message (empty = ready).
     *
     * @return array<string, string>
     */
    public static function problems(string $type, array $d, ?array $extraction): array
    {
        $p = [];
        $invoice = $type === BillingDocument::INVOICE;
        $label = $invoice ? 'Invoice' : 'Quotation';
        if (! $d['number']) {
            $p['data.number'] = "Enter the $label number.";
        }
        if (! $d['date']) {
            $p['data.date'] = "Enter the $label date.";
        }
        if (! $d['buyer']['name']) {
            $p['data.buyer.name'] = 'Enter the customer (Billed To) name.';
        }
        if ($d['buyer']['gstin'] && ! self::gstinValid($d['buyer']['gstin'])) {
            $p['data.buyer.gstin'] = 'The customer GSTIN is not valid (format or check character). Correct it or leave it empty.';
        }
        if (! $d['buyer']['address'] && ! $d['buyer']['state']) {
            $p['data.buyer.address'] = 'Enter the customer (Billed To) address.';
        }
        if (! $d['lines']) {
            $p['data.lines'] = 'Add at least one line.';
        }
        foreach ($d['lines'] as $i => $l) {
            $n = $i + 1;
            if ($invoice && ! $l['hsn']) {
                $p["data.lines.$i.hsn"] = "Line $n: enter the HSN code (4–8 digits).";
            }
            if (! $l['description']) {
                $p["data.lines.$i.description"] = "Line $n: enter the description.";
            }
            if (! ($l['quantity'] > 0)) {
                $p["data.lines.$i.quantity"] = "Line $n: the quantity must be more than 0.";
            }
            if (! ($l['amount'] > 0)) {
                $p["data.lines.$i.amount"] = "Line $n: the amount must be more than 0.";
            } elseif ($l['quantity'] > 0 && $l['rate'] !== null && abs($l['amount'] - $l['quantity'] * $l['rate']) > $l['quantity'] * 0.005 + 0.011) {
                $p["data.lines.$i.amount"] = "Line $n: the amount ₹".number_format($l['amount'], 2).' is not quantity × rate (₹'.number_format($l['quantity'] * $l['rate'], 2).').';
            }
        }
        $tax = $d['tax'];
        if (abs($tax['cgst_rate'] - $tax['sgst_rate']) > 1e-9) {
            $p['data.tax.sgst_rate'] = 'CGST and SGST rates must be equal.';
        }
        if ($tax['igst_rate'] > 0 && ($tax['cgst_rate'] > 0 || $tax['sgst_rate'] > 0)) {
            $p['data.tax.igst_rate'] = 'Use either CGST + SGST (same state) or IGST (another state), not both.';
        }
        // GST amounts kept from the e-Way Bill must agree with the rates (only per-line rounding may differ).
        $taxable = self::totals($d)['taxable'];
        foreach (['cgst' => 'CGST', 'sgst' => 'SGST', 'igst' => 'IGST'] as $k => $name) {
            $given = $tax[$k.'_amount'] ?? null;
            $calc = round($taxable * (float) $tax[$k.'_rate'] / 100, 2);
            if ($given !== null && abs((float) $given - $calc) > self::GST_TOLERANCE) {
                $p["data.tax.{$k}_rate"] = "$name ₹".number_format((float) $given, 2).' from the e-Way Bill is not '.$tax[$k.'_rate'].'% of the taxable amount (₹'.number_format($calc, 2).'). Check the tax rate.';
            }
        }
        $seller = substr((string) config('billing.seller_gstin'), 0, 2);
        if ($d['buyer']['gstin'] && self::gstinValid($d['buyer']['gstin'])) {
            $buyerState = substr($d['buyer']['gstin'], 0, 2);
            if ($buyerState !== $seller && $tax['cgst_rate'] > 0) {
                $p['data.tax.igst_rate'] = 'The customer is in another state (GSTIN '.$buyerState.'): an inter-state supply takes IGST, not CGST + SGST.';
            } elseif ($buyerState === $seller && $tax['igst_rate'] > 0) {
                $p['data.tax.cgst_rate'] = 'The customer is in the same state: use CGST + SGST, not IGST.';
            }
        }
        if ($invoice && $d['eway_bill_no'] && ! preg_match('/^\d{12}$/', $d['eway_bill_no'])) {
            $p['data.eway_bill_no'] = 'The e-Way Bill number has 12 digits.';
        }
        // Every flag raised while reading the e-Way Bill must be resolved (corrected or confirmed) first.
        $open = collect($extraction['flags'] ?? [])->filter(fn ($f) => ! ($f['resolved'] ?? false) && ($f['level'] ?? '') !== 'info');
        if ($open->isNotEmpty()) {
            $p['extraction.flags'] = $open->count().' value'.($open->count() === 1 ? '' : 's').' from the e-Way Bill still need checking: '.$open->pluck('message')->take(3)->implode(' · ');
        }
        // Totals that differ from the e-Way Bill's own totals need an explicit confirmation (flag "totals").
        $src = $extraction['source_totals'] ?? null;
        if (is_array($src) && isset($src['total'])) {
            $mine = self::totals($d);
            $confirmed = collect($extraction['flags'] ?? [])->contains(fn ($f) => ($f['key'] ?? '') === 'totals' && ($f['resolved'] ?? false));
            if (abs($mine['total'] - (float) $src['total']) > 0.05 && ! $confirmed) {
                $p['totals'] = 'The total ₹'.number_format($mine['total'], 2).' differs from the e-Way Bill total ₹'.number_format((float) $src['total'], 2).'. Check the lines and tax rates, or confirm the difference.';
            }
        }

        return $p;
    }

    public static function hash(array $data): string
    {
        return hash('sha256', json_encode($data));
    }

    public static function event(BillingDocument $doc, string $event, ?User $user, string $summary, ?array $changes = null): void
    {
        BillingDocumentEvent::create([
            'billing_document_id' => $doc->id, 'event' => $event, 'summary' => mb_substr($summary, 0, 500), 'changes' => $changes,
            'user_id' => $user?->id, 'user_name' => $user?->name,
        ]);
    }

    /** API shape. */
    public static function present(BillingDocument $doc, bool $full = false): array
    {
        $out = [
            'id' => $doc->id, 'doc_type' => $doc->doc_type, 'number' => $doc->number, 'doc_date' => $doc->doc_date?->format('Y-m-d'),
            'customer_name' => $doc->customer_name, 'customer_gstin' => $doc->customer_gstin, 'eway_bill_no' => $doc->eway_bill_no,
            'total' => (float) $doc->total, 'status' => $doc->status, 'generated_count' => $doc->generated_count,
            'last_generated_at' => $doc->last_generated_at?->toIso8601String(),
            'changed_since_generated' => $doc->last_generated_hash !== null && $doc->last_generated_hash !== self::hash($doc->data),
            'source_name' => $doc->source_name,
            'extraction_method' => $doc->extraction['method'] ?? null,
            'open_flags' => collect($doc->extraction['flags'] ?? [])->filter(fn ($f) => ! ($f['resolved'] ?? false) && ($f['level'] ?? '') !== 'info')->count(),
            'created_at' => $doc->created_at?->toIso8601String(), 'updated_at' => $doc->updated_at?->toIso8601String(),
        ];
        if ($full) {
            $out += [
                'data' => $doc->data, 'totals' => $doc->totals, 'extraction' => $doc->extraction,
                'problems' => self::problems($doc->doc_type, $doc->data, $doc->extraction),
                'events' => $doc->events()->limit(100)->get()->map(fn (BillingDocumentEvent $e) => [
                    'id' => $e->id, 'event' => $e->event, 'summary' => $e->summary, 'user' => $e->user_name, 'at' => $e->created_at?->toIso8601String(),
                ])->all(),
            ];
        }

        return $out;
    }
}
