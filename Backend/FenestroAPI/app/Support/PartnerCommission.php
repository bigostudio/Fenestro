<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\OrderManagement\Order;
use App\Models\PartnerCommissionPayment;
use App\Models\PartnerOfferAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Partner referral commission — the single place these rules live (approved 2026-11-09):
 *
 *  - Eligible SFT  = the lead's admin override, else the SFT of the linked Customer & Orders project, else none.
 *  - Rate          = leads.commission_rate (₹ per SFT, stored on the lead; defaulted from the partner's active
 *                    offer when the lead is created; never changed retroactively by later offers).
 *  - Estimated     = Eligible SFT × Rate (only when both are known).
 *  - Outcome       = first the lead's final status: Lost / Abort (MSRMT-ABRT-*) → Lost, Won → Won (2026-11-09).
 *                    Otherwise: Won when the linked project is PROJECT COMPLETED; Lost when it is PROJECT ABORT, or
 *                    the lead is Archived or Closed; Pending otherwise. (Lead stages such as MSRMT-FULL are NOT outcomes.)
 *  - Earned        = Estimated, only when Won AND the customer has paid the project in full (payment status
 *                    FULLY PAID — aborted and written-off projects never qualify). Otherwise ₹0.
 *  - Received      = commission payments recorded to the partner for the lead (status "paid"); never customer
 *                    receipts.  Outstanding = Earned − Received.
 */
final class PartnerCommission
{
    public const WON = 'won';

    public const LOST = 'lost';

    public const PENDING = 'pending';

    public const OUTCOMES = [self::WON, self::LOST, self::PENDING];

    // ── Offers ──────────────────────────────────────────────────────────────────

    /** The partner's current offer (latest active assignment), even if its validity has not started yet. */
    public static function currentAssignment(int $partnerId): ?PartnerOfferAssignment
    {
        return PartnerOfferAssignment::where('partner_id', $partnerId)->where('status', PartnerOfferAssignment::ACTIVE)->latest('id')->first();
    }

    /** The assignment whose terms apply on $on (business date): active and within its validity dates. */
    public static function applicableAssignment(int $partnerId, ?CarbonInterface $on = null): ?PartnerOfferAssignment
    {
        $day = CarbonImmutable::instance($on ?? now())->setTimezone(LeadWorkflow::timezone())->toDateString();
        $a = self::currentAssignment($partnerId);

        return $a && (! $a->starts_on || $a->starts_on->toDateString() <= $day) && (! $a->ends_on || $a->ends_on->toDateString() >= $day) ? $a : null;
    }

    public static function presentAssignment(?PartnerOfferAssignment $a, bool $admin = false): ?array
    {
        if (! $a) {
            return null;
        }
        $day = CarbonImmutable::now(LeadWorkflow::timezone())->toDateString();
        $state = $a->status !== PartnerOfferAssignment::ACTIVE ? $a->status
            : ($a->starts_on && $a->starts_on->toDateString() > $day ? 'scheduled'
            : ($a->ends_on && $a->ends_on->toDateString() < $day ? 'expired' : 'active'));

        return array_filter([
            'id' => $a->id,
            'offer_id' => $a->offer_id,
            'name' => $a->offer_name,
            'description' => $a->description,
            'commission_rate' => (float) $a->commission_rate,
            'starts_on' => $a->starts_on?->toDateString(),
            'ends_on' => $a->ends_on?->toDateString(),
            'promo_message' => $a->promo_message,
            'eligibility' => $a->eligibility,
            'status' => $a->status,
            'state' => $state, // active | scheduled | expired | superseded | ended
            'assigned_at' => $a->assigned_at?->toIso8601String(),
            'assigned_by' => $admin ? $a->assignedBy?->name : null,
            'ended_at' => $admin ? $a->ended_at?->toIso8601String() : null,
        ], fn ($v, $k) => $v !== null || in_array($k, ['description', 'starts_on', 'ends_on', 'promo_message', 'eligibility', 'offer_id'], true), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Give $partner an offer with customised terms. The previous active assignment is superseded (kept in the
     * history), never overwritten. Existing referrals keep their own commission rates.
     */
    public static function assign(User $partner, array $terms, User $by): PartnerOfferAssignment
    {
        return DB::transaction(function () use ($partner, $terms, $by) {
            User::whereKey($partner->id)->lockForUpdate()->first(); // one assignment at a time per partner
            PartnerOfferAssignment::where('partner_id', $partner->id)->where('status', PartnerOfferAssignment::ACTIVE)
                ->update(['status' => PartnerOfferAssignment::SUPERSEDED, 'ended_at' => now(), 'updated_at' => now()]);

            return PartnerOfferAssignment::create($terms + [
                'partner_id' => $partner->id,
                'status' => PartnerOfferAssignment::ACTIVE,
                'assigned_by' => $by->id,
                'assigned_at' => now(),
            ]);
        });
    }

    /** End the partner's current offer (no offer from now on; history kept). Returns how many were ended. */
    public static function endCurrent(User $partner): int
    {
        return PartnerOfferAssignment::where('partner_id', $partner->id)->where('status', PartnerOfferAssignment::ACTIVE)
            ->update(['status' => PartnerOfferAssignment::ENDED, 'ended_at' => now(), 'updated_at' => now()]);
    }

    /** Default rate for a NEW referral of $partnerId: the applicable offer's rate, or none (left unassigned). */
    public static function defaultFor(?int $partnerId, ?CarbonInterface $on = null): array
    {
        $a = $partnerId ? self::applicableAssignment($partnerId, $on) : null;

        return ['commission_rate' => $a ? (float) $a->commission_rate : null, 'offer_assignment_id' => $a?->id];
    }

    // ── Per-referral figures ─────────────────────────────────────────────────────

    /** @return array{0: string, 1: string} [outcome, reason] */
    public static function outcome(Lead $lead, ?Order $order): array
    {
        // 1. The office's final lead status decides first (approved 2026-11-09): Lost / Abort → Lost, Won → Won.
        $code = (string) $lead->status_code;
        if ($code === LeadWorkflow::LOST) {
            return [self::LOST, 'Marked Lost'];
        }
        if (in_array($code, LeadWorkflow::ABORTS, true)) {
            return [self::LOST, LeadWorkflow::label($code)];
        }
        if ($code === LeadWorkflow::WON) {
            return [self::WON, 'Marked Won'];
        }
        // 2. Otherwise the linked project, then the lead lifecycle (unchanged rules).
        if ($order) {
            if ($order->isAborted()) {
                return [self::LOST, 'Project aborted'];
            }

            return $order->isCompleted() ? [self::WON, 'Project completed'] : [self::PENDING, 'Project in progress'];
        }
        if ($lead->lifecycle === LeadWorkflow::ARCHIVED) {
            return [self::LOST, $lead->closure_reason ?: 'Lead archived'];
        }
        if ($lead->lifecycle === LeadWorkflow::CLOSED) {
            return [self::LOST, $lead->closure_reason ?: 'Lead closed'];
        }

        return [self::PENDING, 'Lead in progress'];
    }

    /** Everything the dashboards show for one referral. Load `order.receipts` and `commission_received` to avoid queries. */
    public static function summary(Lead $lead): array
    {
        $order = $lead->relationLoaded('order') ? $lead->order : $lead->order()->first();
        if ($order && ! $order->relationLoaded('receipts')) {
            $order->load('receipts');
        }
        $override = $lead->eligible_sft_override !== null ? round((float) $lead->eligible_sft_override, 2) : null;
        $projectSft = $order ? round((float) $order->sft, 2) : null;
        $sft = $override ?? $projectSft;
        $rate = $lead->commission_rate !== null ? round((float) $lead->commission_rate, 2) : null;
        $estimated = $sft !== null && $rate !== null ? round($sft * $rate, 2) : null;
        [$outcome, $reason] = self::outcome($lead, $order);
        $customerPaid = $order && $order->paymentStatus() === 'FULLY PAID';

        $state = match (true) {
            $outcome !== self::WON => 'not_won',
            $rate === null => 'rate_missing',
            $sft === null => 'sft_missing',
            // A lead marked Won earns nothing until its linked project is completed (Won never completes a project).
            ! $order || ! $order->isCompleted() => 'project_not_completed',
            ! $customerPaid => 'awaiting_customer_payment',
            default => 'earned',
        };
        $earned = $state === 'earned' ? (float) $estimated : 0.0;
        $received = array_key_exists('commission_received', $lead->getAttributes())
            ? round((float) $lead->getAttribute('commission_received'), 2)
            : round((float) $lead->commissionPayments()->where('status', PartnerCommissionPayment::PAID)->sum('amount'), 2);

        return [
            'eligible_sft' => $sft,
            'sft_source' => $override !== null ? 'override' : ($order ? 'project' : null),
            'project_sft' => $projectSft,
            'sft_override' => $override,
            'commission_rate' => $rate,
            'estimated_commission' => $estimated,
            'outcome' => $outcome,
            'outcome_reason' => $reason,
            'project' => $order ? [
                'code' => $order->code,
                'name' => $order->project,
                'stage' => $order->projectStatusLabel() ?: 'YET TO SHARE',
                'completed' => $order->isCompleted(),
                'aborted' => $order->isAborted(),
                'customer_payment_status' => $order->paymentStatus(),
            ] : null,
            'project_stage' => $order ? ($order->projectStatusLabel() ?: 'YET TO SHARE') : LeadWorkflow::label($lead->status_code),
            'stage_source' => $order ? 'project' : 'lead',
            'earned_state' => $state,
            'commission_earned' => round($earned, 2),
            'commission_received' => $received,
            'commission_outstanding' => round($earned - $received, 2),
        ];
    }

    /** Totals for a set of summaries (each referral counted once; SFT from Won referrals only). */
    public static function kpis(iterable $summaries): array
    {
        $k = ['total' => 0, 'won' => 0, 'lost' => 0, 'pending' => 0, 'total_sft' => 0.0, 'earned' => 0.0, 'received' => 0.0];
        foreach ($summaries as $s) {
            $k['total']++;
            $k[$s['outcome']]++;
            if ($s['outcome'] === self::WON && $s['eligible_sft'] !== null) {
                $k['total_sft'] += $s['eligible_sft'];
            }
            $k['earned'] += $s['commission_earned'];
            $k['received'] += $s['commission_received'];
        }
        foreach (['total_sft', 'earned', 'received'] as $f) {
            $k[$f] = round($k[$f], 2);
        }
        $k['outstanding'] = round($k['earned'] - $k['received'], 2);

        return $k;
    }

    // ── Referral period ─────────────────────────────────────────────────────────

    /**
     * Referral period on the lead's created date (business time zone). Default: the last three calendar months
     * including the current one — the 1st of the month two months ago up to today.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, is_default: bool}
     */
    public static function range(?string $from, ?string $to): array
    {
        $tz = LeadWorkflow::timezone();
        $today = CarbonImmutable::now($tz)->startOfDay();
        $f = $from ? CarbonImmutable::createFromFormat('!Y-m-d', $from, $tz) : self::defaultFrom();
        $t = $to ? CarbonImmutable::createFromFormat('!Y-m-d', $to, $tz) : $today;

        return ['from' => $f->startOfDay(), 'to' => $t->endOfDay(), 'is_default' => ! $from && ! $to];
    }

    /** Every referral up to today: the Referrals and Commission Payments pages show the partner's whole history. */
    public static function allTimeRange(): array
    {
        $tz = LeadWorkflow::timezone();

        return [
            'from' => CarbonImmutable::create(2000, 1, 1, 0, 0, 0, $tz),
            'to' => CarbonImmutable::now($tz)->endOfDay(),
            'is_default' => false,
            'all' => true,
        ];
    }

    /**
     * Dashboard charts for one period, built only from summary() results (no separate commission maths).
     * $leads and $summaries are in the same order. Buckets by referral date (business time zone):
     * months, or quarters / years when the period is long.
     */
    public static function analytics($leads, $summaries, array $range): array
    {
        $tz = LeadWorkflow::timezone();
        $leads = collect($leads)->values();
        $from = $range['from']->setTimezone($tz);
        $to = $range['to']->setTimezone($tz);
        if (! empty($range['all'])) { // all time: start at the first referral, not at the open-ended start
            $first = $leads->min('created_at');
            $from = $first ? CarbonImmutable::parse($first)->setTimezone($tz) : $to;
        }
        $months = ($to->year - $from->year) * 12 + $to->month - $from->month + 1;
        $unit = $months <= 24 ? 'month' : ($months <= 72 ? 'quarter' : 'year');
        $keyOf = fn (CarbonImmutable $d) => match ($unit) {
            'month' => $d->format('Y-m'),
            'quarter' => $d->year.'-Q'.$d->quarter,
            default => (string) $d->year,
        };
        $labelOf = fn (CarbonImmutable $d) => match ($unit) {
            'month' => $d->format('M Y'),
            'quarter' => 'Q'.$d->quarter.' '.$d->year,
            default => (string) $d->year,
        };
        $blank = ['total' => 0, 'won' => 0, 'lost' => 0, 'pending' => 0, 'sft' => 0.0, 'earned' => 0.0, 'received' => 0.0];

        $series = [];
        for ($d = $from->startOfMonth(); $d->lessThanOrEqualTo($to); $d = $d->addMonthNoOverflow()) {
            $series[$keyOf($d)] ??= ['key' => $keyOf($d), 'label' => $labelOf($d)] + $blank;
        }

        $stages = [];
        foreach (collect($summaries)->values() as $i => $s) {
            $created = CarbonImmutable::parse($leads[$i]->created_at)->setTimezone($tz);
            $k = $keyOf($created);
            $series[$k] ??= ['key' => $k, 'label' => $labelOf($created)] + $blank;
            $series[$k]['total']++;
            $series[$k][$s['outcome']]++;
            if ($s['outcome'] === self::WON && $s['eligible_sft'] !== null) {
                $series[$k]['sft'] += $s['eligible_sft'];
            }
            $series[$k]['earned'] += $s['commission_earned'];
            $series[$k]['received'] += $s['commission_received'];

            $sk = $s['stage_source'].'|'.$s['project_stage'];
            $stages[$sk] ??= ['stage' => $s['project_stage'], 'source' => $s['stage_source'], 'count' => 0];
            $stages[$sk]['count']++;
        }

        $series = collect($series)->sortKeys()->map(function ($b) {
            foreach (['sft', 'earned', 'received'] as $f) {
                $b[$f] = round($b[$f], 2);
            }

            return $b;
        })->values()->all();
        $stages = collect($stages)->sortBy([['count', 'desc'], ['stage', 'asc']])->values()->all();

        return ['unit' => $unit, 'series' => $series, 'stages' => $stages];
    }

    public static function defaultFrom(): CarbonImmutable
    {
        return CarbonImmutable::now(LeadWorkflow::timezone())->startOfMonth()->subMonthsNoOverflow(2)->startOfDay();
    }

    public static function presentRange(array $r): array
    {
        return [
            'from' => $r['from']->toDateString(), 'to' => $r['to']->toDateString(), 'is_default' => $r['is_default'],
            'default_from' => self::defaultFrom()->toDateString(), 'default_to' => CarbonImmutable::now(LeadWorkflow::timezone())->toDateString(),
            'label' => ! empty($r['all']) ? 'All time' : $r['from']->format('d M Y').' – '.$r['to']->format('d M Y'),
            'is_all' => ! empty($r['all']),
            'field' => 'referral_date',
        ];
    }

    /** One partner's referrals created in the period, with what summary() needs pre-loaded. */
    public static function partnerLeads(int $partnerId, array $range)
    {
        return Lead::where('referral_partner_id', $partnerId)
            ->whereBetween('created_at', [$range['from']->utc(), $range['to']->utc()])
            ->with(['order.receipts'])
            ->withSum(['commissionPayments as commission_received' => fn ($q) => $q->where('status', PartnerCommissionPayment::PAID)], 'amount')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(5000)->get();
    }

    // ── Admin writes ────────────────────────────────────────────────────────────

    /**
     * Link (or unlink with null) the Customer & Orders project of a referral. One project per referral and one
     * referral per project. Call inside the lead-update transaction. Returns [old code, new code].
     *
     * @throws LeadConflict
     */
    public static function linkOrder(Lead $lead, ?string $code): array
    {
        $current = Order::where('lead_id', $lead->id)->lockForUpdate()->first();
        $code = $code !== null && trim($code) !== '' ? trim($code) : null;
        if ($code === null) {
            if ($current) {
                Order::whereKey($current->id)->update(['lead_id' => null]);
            }

            return [$current?->code, null];
        }
        $order = Order::where('code', $code)->lockForUpdate()->first();
        if (! $order) {
            throw new LeadConflict("Project {$code} was not found in Customer & Orders.");
        }
        if ($order->lead_id && (int) $order->lead_id !== (int) $lead->id) {
            $other = Lead::find($order->lead_id);
            throw new LeadConflict("Project {$code} is already linked to lead ".($other?->lead_no ?? '#'.$order->lead_id).'. Unlink it there first.');
        }
        if ($current && $current->id !== $order->id) {
            Order::whereKey($current->id)->update(['lead_id' => null]);
        }
        Order::whereKey($order->id)->update(['lead_id' => $lead->id]);

        return [$current?->code, $order->code];
    }

    /**
     * Record a commission payment for one referral. The partner is the lead's referral partner (never taken from
     * the request). Allowed only on earned commission, up to the referral's outstanding amount; the reference must
     * be unique for the partner.
     *
     * @throws ValidationException
     */
    public static function recordPayment(Lead $lead, array $in, User $by): PartnerCommissionPayment
    {
        return DB::transaction(function () use ($lead, $in, $by) {
            /** @var Lead $l */
            $l = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            if (! $l->referral_partner_id) {
                throw ValidationException::withMessages(['lead_id' => 'This lead has no referral partner, so no commission is payable.']);
            }
            $s = self::summary($l);
            if ($s['earned_state'] !== 'earned') {
                throw ValidationException::withMessages(['lead_id' => 'No commission has been earned on this referral yet ('.self::stateText($s['earned_state']).').']);
            }
            $amount = round((float) $in['amount'], 2);
            if ($amount > $s['commission_outstanding'] + 0.001) {
                throw ValidationException::withMessages(['amount' => 'The amount is more than the outstanding commission (₹'.number_format($s['commission_outstanding'], 2).').']);
            }
            $reference = trim((string) $in['reference']);
            if (PartnerCommissionPayment::where('partner_id', $l->referral_partner_id)->where('reference', $reference)->exists()) {
                throw ValidationException::withMessages(['reference' => 'A payment with this reference is already recorded for this partner.']);
            }

            return PartnerCommissionPayment::create([
                'partner_id' => $l->referral_partner_id,
                'lead_id' => $l->id,
                'lead_no' => $l->lead_no,
                'customer_name' => $l->client_name,
                'amount' => $amount,
                'paid_on' => $in['paid_on'],
                'reference' => $reference,
                'notes' => isset($in['notes']) && trim((string) $in['notes']) !== '' ? trim((string) $in['notes']) : null,
                'status' => PartnerCommissionPayment::PAID,
                'recorded_by' => $by->id,
            ]);
        });
    }

    public static function stateText(string $state): string
    {
        return match ($state) {
            'not_won' => 'the referral is not won',
            'rate_missing' => 'no commission rate is assigned',
            'sft_missing' => 'no eligible SFT is known',
            'project_not_completed' => 'the linked project is not completed',
            'awaiting_customer_payment' => 'the customer has not paid the project in full',
            default => $state,
        };
    }

    public static function presentPayment(PartnerCommissionPayment $p, bool $admin = false): array
    {
        return array_merge([
            'id' => $p->id,
            'lead_id' => $p->lead_id,
            'lead_no' => $p->lead_no,
            'customer_name' => $p->customer_name,
            'amount' => (float) $p->amount,
            'paid_on' => $p->paid_on?->toDateString(),
            'reference' => $p->reference,
            'notes' => $p->notes,
            'status' => $p->status,
        ], $admin ? [
            'partner_id' => $p->partner_id,
            'partner_name' => $p->partner ? PartnerAccount::present($p->partner)['name'] : null,
            'void_reason' => $p->void_reason,
            'voided_at' => $p->voided_at?->toIso8601String(),
            'recorded_by' => $p->recordedBy?->name,
            'recorded_at' => $p->created_at?->toIso8601String(),
        ] : []);
    }
}
