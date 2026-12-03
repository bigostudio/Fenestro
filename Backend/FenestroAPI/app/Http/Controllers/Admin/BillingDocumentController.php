<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Billing\BillingDocument;
use App\Support\BillingDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin → Invoice & Quotation (2026-11-20).
 *
 * The admin page reads the e-Way Bill PDF in the browser (text, or OCR for a scan), shows every value for checking and
 * draws the I66-layout PDF. The PDF itself never reaches the server (2026-11-24): only the values read from it, its
 * file name and its SHA-256 fingerprint are saved, for the history and duplicate detection. This controller stores the
 * document, recalculates all totals, refuses to generate while anything is missing, invalid or unchecked, and keeps a
 * history of every change. Documents are separate from customer orders; each keeps its own snapshot of the buyer.
 */
class BillingDocumentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['type' => ['nullable', 'in:invoice,quotation'], 'q' => ['nullable', 'string', 'max:80']]);
        $q = BillingDocument::query()->orderByDesc('updated_at')->orderByDesc('id');
        if ($f['type'] ?? null) {
            $q->where('doc_type', $f['type']);
        }
        if ($term = trim((string) ($f['q'] ?? ''))) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
            $q->where(fn ($w) => $w->where('number', 'like', $like)->orWhere('customer_name', 'like', $like)
                ->orWhere('customer_gstin', 'like', $like)->orWhere('eway_bill_no', 'like', str_replace(' ', '', $like)));
        }

        return response()->json([
            'data' => $q->limit(200)->get()->map(fn ($d) => BillingDocuments::present($d))->all(),
            'config' => $this->config(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => BillingDocuments::present($this->find($id), true), 'config' => $this->config()]);
    }

    /**
     * New document (JSON): `doc_type`, `data`, `extraction` and, for an uploaded e-Way Bill, its `source_name` and
     * `source_sha256` (the fingerprint of the PDF, worked out in the browser). The PDF itself is never sent or stored.
     *
     * Duplicates (unless `allow_duplicate`): the same PDF (fingerprint) or, for an invoice, the same e-Way Bill number
     * (also a re-scan or re-print of it); a document number that already exists is always refused.
     */
    public function store(Request $request): JsonResponse
    {
        $this->decodeJsonFields($request);
        $request->validate(BillingDocuments::rules() + [
            'source' => ['prohibited'],
            'source_name' => ['nullable', 'string', 'max:200', 'not_regex:/[<>]/'],
            'source_sha256' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'allow_duplicate' => ['nullable', 'boolean'],
        ], ['source.prohibited' => 'e-Way Bill PDFs are not stored on the server: only the details read from them are saved.']);
        $type = $request->input('doc_type');
        $data = BillingDocuments::normalize($request->input('data'));
        $extraction = $request->input('extraction');
        $name = $request->input('source_name');
        $sha = $request->input('source_sha256');
        $ewb = $type === BillingDocument::INVOICE ? ($data['eway_bill_no'] ?? null) : null;

        if (($sha || $ewb) && ! $request->boolean('allow_duplicate') && ($dup = $this->duplicate($sha, $ewb))) {
            return response()->json($dup, 409);
        }
        $this->assertUniqueNumber($type, $data['number'], null);

        $doc = DB::transaction(function () use ($request, $type, $data, $extraction, $name, $sha) {
            $doc = BillingDocument::create($this->columns($type, $data) + [
                'data' => $data, 'totals' => BillingDocuments::totals($data), 'extraction' => $extraction, 'status' => 'draft',
                'source_path' => null, 'source_name' => $name ? mb_substr($name, 0, 200) : null, 'source_sha256' => $sha,
                'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
            ]);
            $how = $name ? ' from '.$doc->source_name.' ('.(($extraction['method'] ?? '') === 'ocr' ? 'scanned PDF, read by OCR' : 'PDF text').')' : ' (typed by hand)';
            BillingDocuments::event($doc, 'created', $request->user(), ucfirst($type).' draft created'.$how);

            return $doc;
        });

        return response()->json(['message' => ucfirst($type).' draft saved.', 'data' => BillingDocuments::present($doc->fresh(), true)], 201);
    }

    /**
     * Read-only duplicate check, used right after an e-Way Bill is read (nothing is saved): the same PDF (fingerprint)
     * or, for an invoice, the same e-Way Bill number. `existing` is null when there is none.
     */
    public function checkDuplicate(Request $request): JsonResponse
    {
        $f = $request->validate([
            'doc_type' => ['required', 'in:'.implode(',', BillingDocument::TYPES)],
            'source_sha256' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'eway_bill_no' => ['nullable', 'regex:/^\d{12}$/'],
        ]);
        $ewb = $f['doc_type'] === BillingDocument::INVOICE ? ($f['eway_bill_no'] ?? null) : null;
        $sha = $f['source_sha256'] ?? null;

        return response()->json(($sha || $ewb ? $this->duplicate($sha, $ewb) : null) ?? ['existing' => null]);
    }

    /** The first saved document with this PDF fingerprint or (invoice) e-Way Bill number, as a 409-style answer. */
    private function duplicate(?string $sha, ?string $ewb): ?array
    {
        $existing = BillingDocument::where(fn ($q) => $q
            ->when($sha, fn ($w) => $w->orWhere('source_sha256', $sha))
            ->when($ewb, fn ($w) => $w->orWhere(fn ($e) => $e->where('doc_type', BillingDocument::INVOICE)->where('eway_bill_no', $ewb))))
            ->orderBy('id')->first();
        if (! $existing) {
            return null;
        }
        $what = $sha && $existing->source_sha256 === $sha ? 'This PDF was already uploaded' : 'An invoice for e-Way Bill '.$ewb.' already exists';

        return [
            'message' => $what.': '.ucfirst($existing->doc_type).' '.($existing->number ?? '#'.$existing->id).'. Open it from the history, or save this one as a new document.',
            'existing' => BillingDocuments::present($existing),
        ];
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $doc = $this->find($id);
        $request->validate(BillingDocuments::rules());
        $type = $request->input('doc_type');
        $data = BillingDocuments::normalize($request->input('data'));
        $this->assertUniqueNumber($type, $data['number'], $doc->id);
        $oldTotal = (float) $doc->total;
        $before = $doc->data;
        DB::transaction(function () use ($doc, $request, $type, $data) {
            $doc->fill($this->columns($type, $data) + [
                'data' => $data, 'totals' => BillingDocuments::totals($data), 'extraction' => $request->input('extraction', $doc->extraction),
                'updated_by' => $request->user()->id,
            ])->save();
        });
        $changed = collect(['number', 'date', 'eway_bill_no', 'buyer', 'ship_to', 'lines', 'tax', 'transport', 'notes'])
            ->filter(fn ($k) => json_encode($before[$k] ?? null) !== json_encode($data[$k]))->values()->all();
        if ($changed || $before === null) {
            BillingDocuments::event($doc, 'saved', $request->user(), 'Saved: '.($changed ? implode(', ', str_replace('_', ' ', $changed)) : 'details')
                .((float) $doc->total !== $oldTotal ? ' · total ₹'.number_format($oldTotal, 2).' → ₹'.number_format((float) $doc->total, 2) : ''));
        }

        return response()->json(['message' => 'Saved.', 'data' => BillingDocuments::present($doc->fresh(), true)]);
    }

    /**
     * Generate / regenerate: only when nothing is missing, invalid or unchecked. Returns the server's totals, which
     * the page prints. The PDF is drawn in the browser from exactly this data.
     */
    public function generate(Request $request, int $id): JsonResponse
    {
        $doc = $this->find($id);
        $problems = BillingDocuments::problems($doc->doc_type, $doc->data, $doc->extraction);
        if ($problems) {
            return response()->json(['message' => 'The document cannot be generated yet: '.reset($problems), 'errors' => array_map(fn ($m) => [$m], $problems)], 422);
        }
        $again = $doc->generated_count > 0;
        $doc->forceFill([
            'status' => 'final', 'generated_count' => $doc->generated_count + 1, 'last_generated_at' => now(),
            'last_generated_hash' => BillingDocuments::hash($doc->data), 'totals' => BillingDocuments::totals($doc->data),
        ])->save();
        BillingDocuments::event($doc, $again ? 'regenerated' : 'generated', $request->user(),
            ($again ? 'PDF regenerated' : 'PDF generated').' · total ₹'.number_format((float) $doc->total, 2));

        return response()->json(['message' => $again ? 'PDF regenerated.' : 'PDF generated.', 'data' => BillingDocuments::present($doc->fresh(), true)]);
    }

    /** Remove (soft delete): kept with its history, never erased. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $doc = $this->find($id);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:300', 'not_regex:/[<>]/']])['reason'] ?? null;
        DB::transaction(function () use ($doc, $request, $reason) {
            $doc->forceFill(['deleted_by' => $request->user()->id])->save();
            $doc->delete();
            BillingDocuments::event($doc, 'removed', $request->user(), 'Removed from the list'.($reason ? ': '.$reason : ''));
        });

        return response()->json(['message' => ucfirst($doc->doc_type).' removed (kept in the history).']);
    }

    private function find(int $id): BillingDocument
    {
        return BillingDocument::findOrFail($id);
    }

    private function columns(string $type, array $data): array
    {
        $t = BillingDocuments::totals($data);

        return [
            'doc_type' => $type, 'number' => $data['number'], 'doc_date' => $data['date'],
            'customer_name' => $data['buyer']['name'] ? mb_substr($data['buyer']['name'], 0, 150) : null,
            'customer_gstin' => $data['buyer']['gstin'] ? mb_substr($data['buyer']['gstin'], 0, 15) : null,
            'eway_bill_no' => $type === BillingDocument::INVOICE && $data['eway_bill_no'] ? $data['eway_bill_no'] : null,
            'total' => $t['total'],
        ];
    }

    /** One invoice (or quotation) per number. */
    private function assertUniqueNumber(string $type, ?string $number, ?int $except): void
    {
        if (! $number) {
            return;
        }
        $clash = BillingDocument::where('doc_type', $type)->whereRaw('upper(number) = ?', [strtoupper($number)])
            ->when($except, fn ($q) => $q->where('id', '!=', $except))->first();
        if ($clash) {
            throw ValidationException::withMessages(['data.number' => ucfirst($type).' '.$clash->number.' already exists (saved '.$clash->created_at?->format('d M Y').'). Open it from the history, or use another number.']);
        }
    }

    /** `data` / `extraction` may arrive as JSON text (form posts). */
    private function decodeJsonFields(Request $request): void
    {
        foreach (['data', 'extraction'] as $k) {
            $v = $request->input($k);
            if (is_string($v)) {
                $decoded = json_decode($v, true);
                if (! is_array($decoded)) {
                    throw ValidationException::withMessages([$k => 'The '.$k.' could not be read.']);
                }
                $request->merge([$k => $decoded]);
            }
        }
    }

    private function config(): array
    {
        return [
            'seller_gstin' => config('billing.seller_gstin'),
            'gst_rates' => config('billing.gst_rates'),
            'igst_rates' => config('billing.igst_rates'),
            'source_max_kb' => (int) config('billing.source_max_kb'),
            'max_lines' => (int) config('billing.max_lines'),
            'today' => now(config('action_hub.timezone', 'Asia/Kolkata'))->toDateString(),
        ];
    }
}
