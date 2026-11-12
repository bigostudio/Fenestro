<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\PartnerCommissionPayment;
use App\Support\LeadWorkflow;
use App\Support\PartnerAccount;
use App\Support\PartnerCommission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin → Partners → Commission Payments: money paid TO referral partners (never customer receipts).
 * Recording is transactional and capped at the referral's outstanding commission; entries are voided, not deleted.
 */
class CommissionPaymentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['partner_id' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:paid,void,all']]);
        $q = trim((string) ($data['q'] ?? ''));
        $rows = PartnerCommissionPayment::with(['partner', 'recordedBy:id,name'])
            ->when($data['partner_id'] ?? null, fn ($w, $id) => $w->where('partner_id', $id))
            ->when(($data['status'] ?? 'all') !== 'all', fn ($w) => $w->where('status', $data['status']))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('reference', 'like', "%{$q}%")->orWhere('lead_no', 'like', "%{$q}%")->orWhere('customer_name', 'like', "%{$q}%")))
            ->orderByDesc('paid_on')->orderByDesc('id')->limit(1000)->get();

        return response()->json([
            'data' => $rows->map(fn ($p) => PartnerCommission::presentPayment($p, true))->values(),
            'total_paid' => round((float) $rows->where('status', PartnerCommissionPayment::PAID)->sum('amount'), 2),
        ]);
    }

    /** Referrals with earned commission still outstanding (for the "Record payment" dialog). */
    public function payable(Request $request): JsonResponse
    {
        $data = $request->validate(['partner_id' => ['nullable', 'integer']]);
        $leads = Lead::whereNotNull('referral_partner_id')
            ->when($data['partner_id'] ?? null, fn ($w, $id) => $w->where('referral_partner_id', $id))
            ->whereHas('order')
            ->with(['order.receipts', 'partner'])
            ->withSum(['commissionPayments as commission_received' => fn ($q) => $q->where('status', PartnerCommissionPayment::PAID)], 'amount')
            ->orderByDesc('id')->limit(2000)->get();

        $rows = $leads->map(function (Lead $l) {
            $s = PartnerCommission::summary($l);

            return $s['earned_state'] === 'earned' && $s['commission_outstanding'] > 0 ? [
                'lead_id' => $l->id, 'lead_no' => $l->lead_no, 'customer_name' => $l->client_name,
                'partner_id' => $l->referral_partner_id, 'partner_name' => $l->partner ? PartnerAccount::present($l->partner)['name'] : null,
                'project' => $s['project']['code'] ?? null, 'eligible_sft' => $s['eligible_sft'], 'commission_rate' => $s['commission_rate'],
                'earned' => $s['commission_earned'], 'received' => $s['commission_received'], 'outstanding' => $s['commission_outstanding'],
            ] : null;
        })->filter()->values();

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lead_id' => ['required', 'integer', 'exists:leads,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:100000000', 'decimal:0,2'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(LeadWorkflow::timezone())->toDateString()],
            'reference' => ['required', 'string', 'max:100', 'not_regex:/[<>]/'],
            'notes' => ['nullable', 'string', 'max:1000', 'not_regex:/[<>]/'],
        ], ['paid_on.before_or_equal' => 'The payment date cannot be in the future.']);
        $payment = PartnerCommission::recordPayment(Lead::findOrFail($data['lead_id']), $data, $request->user());

        return response()->json([
            'message' => '₹'.number_format((float) $payment->amount, 2)." commission payment recorded for {$payment->lead_no}.",
            'data' => PartnerCommission::presentPayment($payment->load(['partner', 'recordedBy:id,name']), true),
        ], 201);
    }

    /** Cancel a wrong entry (kept with the reason; it no longer counts as received). */
    public function void(Request $request, PartnerCommissionPayment $payment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500', 'not_regex:/[<>]/']]);
        if ($payment->status === PartnerCommissionPayment::VOID) {
            return response()->json(['message' => 'This payment is already void.'], 422);
        }
        $payment->forceFill(['status' => PartnerCommissionPayment::VOID, 'void_reason' => trim($data['reason']), 'voided_by' => $request->user()->id, 'voided_at' => now()])->save();

        return response()->json(['message' => "Payment {$payment->reference} voided. It no longer counts as received.", 'data' => PartnerCommission::presentPayment($payment->load(['partner', 'recordedBy:id,name']), true)]);
    }
}
