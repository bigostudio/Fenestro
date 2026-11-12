<?php

namespace App\Http\Controllers\Partner;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\PartnerCommissionPayment;
use App\Support\PartnerAccount;
use App\Support\PartnerCommission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Partner Portal → My Offers / My Referrals / commission payments. Read-only. Every query is scoped to the
 * signed-in partner on the server (auth()->id()); no partner id is ever taken from the request.
 */
class CommissionController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $partnerId = $this->partnerId();
        $range = $this->range($request);
        $leads = PartnerCommission::partnerLeads($partnerId, $range);
        $summaries = $leads->map(fn (Lead $l) => PartnerCommission::summary($l));

        return response()->json([
            'range' => PartnerCommission::presentRange($range),
            'offer' => PartnerCommission::presentAssignment(PartnerCommission::currentAssignment($partnerId)),
            'kpis' => PartnerCommission::kpis($summaries),
            'analytics' => PartnerCommission::analytics($leads, $summaries, $range),
        ]);
    }

    /** The partner's current offer only — the banner shown on every Partner Portal page. */
    public function offer(): JsonResponse
    {
        return response()->json([
            'offer' => PartnerCommission::presentAssignment(PartnerCommission::currentAssignment($this->partnerId())),
        ]);
    }

    public function referrals(Request $request): JsonResponse
    {
        $partnerId = $this->partnerId();
        $range = $this->range($request);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'outcome' => ['nullable', 'in:all,won,lost,pending'],
            'sort' => ['nullable', 'in:referral_date,lead_no,customer,eligible_sft,commission_rate,estimated_commission,outcome'],
            'dir' => ['nullable', 'in:asc,desc'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'in:10,25,50,100'],
        ]);
        $user = $request->user();
        $referredBy = PartnerAccount::present($user)['name'];

        $rows = PartnerCommission::partnerLeads($partnerId, $range)->map(function (Lead $l) use ($referredBy) {
            $s = PartnerCommission::summary($l);

            return [
                'id' => $l->id,
                'lead_no' => $l->lead_no,
                'referred_by' => $referredBy,
                'customer_name' => $l->client_name,
                'type' => $l->type,
                'project' => $s['project'] ? trim($s['project']['code'].' · '.$s['project']['name']) : null,
                'eligible_sft' => $s['eligible_sft'],
                'commission_rate' => $s['commission_rate'],
                'estimated_commission' => $s['estimated_commission'],
                'project_stage' => $s['project_stage'],
                'stage_source' => $s['stage_source'],
                'outcome' => $s['outcome'],
                'outcome_reason' => $s['outcome_reason'],
                'earned_state' => $s['earned_state'],
                'commission_earned' => $s['commission_earned'],
                'commission_received' => $s['commission_received'],
                'commission_outstanding' => $s['commission_outstanding'],
                'referral_date' => $l->created_at?->toIso8601String(),
            ];
        });

        $q = mb_strtolower(trim((string) ($data['q'] ?? '')));
        if ($q !== '') {
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower($r['customer_name'].' '.$r['lead_no'].' '.$r['project']), $q));
        }
        $outcome = $data['outcome'] ?? 'all';
        $counts = ['all' => $rows->count()] + collect(PartnerCommission::OUTCOMES)->mapWithKeys(fn ($o) => [$o => $rows->where('outcome', $o)->count()])->all();
        if ($outcome !== 'all') {
            $rows = $rows->where('outcome', $outcome);
        }
        $sort = $data['sort'] ?? 'referral_date';
        $desc = ($data['dir'] ?? ($sort === 'referral_date' ? 'desc' : 'asc')) === 'desc';
        $key = fn ($r) => match ($sort) {
            'customer' => mb_strtolower($r['customer_name']),
            'outcome' => array_search($r['outcome'], PartnerCommission::OUTCOMES, true),
            'referral_date' => $r['referral_date'].sprintf('%010d', $r['id']),
            default => $r[$sort] ?? ($desc ? -INF : INF), // blanks last
        };
        $rows = $rows->sortBy($key, $sort === 'customer' ? SORT_NATURAL : SORT_REGULAR, $desc)->values();

        $perPage = (int) ($data['per_page'] ?? 10);
        $total = $rows->count();
        $last = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($data['page'] ?? 1), $last);

        return response()->json([
            'range' => PartnerCommission::presentRange($range),
            'data' => $rows->forPage($page, $perPage)->values(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $last, 'counts' => $counts, 'sort' => $sort, 'dir' => $desc ? 'desc' : 'asc'],
        ]);
    }

    /** Commission paid to this partner for referrals made in the period (the same set the KPIs use). */
    public function payments(Request $request): JsonResponse
    {
        $partnerId = $this->partnerId();
        $range = $this->range($request);
        $leads = PartnerCommission::partnerLeads($partnerId, $range);
        // The referral's linked project (already loaded), shown beside the customer on the Commission Payments page.
        $projects = $leads->mapWithKeys(fn (Lead $l) => [$l->id => $l->order ? trim($l->order->code.' · '.$l->order->project, ' ·') : null]);
        $rows = PartnerCommissionPayment::where('partner_id', $partnerId)->whereIn('lead_id', $leads->pluck('id'))
            ->orderByDesc('paid_on')->orderByDesc('id')->get();

        return response()->json([
            'range' => PartnerCommission::presentRange($range),
            'data' => $rows->map(fn ($p) => PartnerCommission::presentPayment($p) + ['project' => $projects[$p->lead_id] ?? null])->values(),
            'total_paid' => round((float) $rows->where('status', PartnerCommissionPayment::PAID)->sum('amount'), 2),
        ]);
    }

    /** Only a partner session (or a referral-partner account) has a partner dashboard; scoped to that account. */
    private function partnerId(): int
    {
        $user = auth()->user();
        abort_unless($user && (PartnerAccount::isPartnerSession() || $user->role === 'referral_partner') && PartnerAccount::isApproved($user), 403, 'Partner access required.');

        return (int) $user->id;
    }

    private function range(Request $request): array
    {
        $data = $request->validate([
            'period' => ['nullable', 'in:all'],
            'from' => ['nullable', 'date_format:Y-m-d', 'prohibited_if:period,all'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from', 'prohibited_if:period,all'],
        ], ['to.after_or_equal' => 'The end date cannot be earlier than the start date.']);

        // period=all: every referral the partner has made (Referrals and Commission Payments pages).
        if (($data['period'] ?? null) === 'all') {
            return PartnerCommission::allTimeRange();
        }

        return PartnerCommission::range($data['from'] ?? null, $data['to'] ?? null);
    }
}
