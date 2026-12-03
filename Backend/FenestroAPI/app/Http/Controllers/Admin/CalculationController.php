<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Calculation\CalcAudit;
use App\Models\Calculation\CalcMonth;
use App\Models\Calculation\CalcPartner;
use App\Models\Calculation\CalcPartnerVersion;
use App\Models\Calculation\CalcProject;
use App\Models\OrderManagement\Order;
use App\Models\User;
use App\Support\Calculation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Invoice & Quotation → Calculation (2026-11-26). Every route is behind `admin` + `super_admin`: any other account gets
 * a 404. Projects are independent; each project has one calculation per month. Saving keeps a month as a draft;
 * finalizing freezes its inputs, partner percentages and results in a snapshot that later partner or deduction
 * changes never touch. A finalized month can only be changed after an explicit, audited reopen with a reason.
 */
class CalculationController extends Controller
{
    public function access(): JsonResponse
    {
        return response()->json(['ok' => true, 'current_month' => now()->format('Y-m')]);
    }

    /* ----------------------------------------------------------------- partners */

    public function partners(): JsonResponse
    {
        return response()->json($this->partnersPayload());
    }

    public function savePartners(Request $request): JsonResponse
    {
        $v = $request->validate([
            'effective_from' => ['required', 'string', 'regex:'.Calculation::MONTH_RE],
            'note' => ['nullable', 'string', 'max:300'],
            'partners' => ['required', 'array', 'min:1', 'max:50'],
            'partners.*.id' => ['nullable', 'integer'],
            'partners.*.name' => ['required', 'string', 'max:80'],
            'partners.*.pct' => ['required', 'string', 'max:12'],
        ]);

        $rows = [];
        $seen = [];
        foreach ($v['partners'] as $i => $p) {
            $name = trim(preg_replace('/\s+/', ' ', $p['name']));
            if ($name === '') {
                throw ValidationException::withMessages(["partners.$i.name" => 'Enter the partner name.']);
            }
            if (isset($seen[mb_strtolower($name)])) {
                throw ValidationException::withMessages(["partners.$i.name" => "Partner \"$name\" is listed twice."]);
            }
            $seen[mb_strtolower($name)] = true;
            $pct = Calculation::pct($p['pct'], "partners.$i.pct");
            if ($pct === null) {
                throw ValidationException::withMessages(["partners.$i.pct" => 'Enter the percentage.']);
            }
            $id = $p['id'] ?? null;
            if ($id !== null && ! CalcPartner::whereKey($id)->exists()) {
                throw ValidationException::withMessages(["partners.$i.id" => 'Unknown partner.']);
            }
            if ($id !== null && in_array($id, array_column($rows, 'id'), true)) {
                throw ValidationException::withMessages(["partners.$i.id" => 'This partner is listed twice.']);
            }
            $rows[] = ['id' => $id, 'name' => $name, 'pct' => $pct];
        }

        $user = $this->user();
        DB::transaction(function () use ($v, $rows, $user) {
            $version = CalcPartnerVersion::with('items')->where('effective_from', $v['effective_from'])->first();
            $before = $version ? $this->versionPayload($version) : null;
            if (! $version) {
                $version = CalcPartnerVersion::create(['effective_from' => $v['effective_from'], 'note' => $v['note'] ?? null, 'created_by' => $user->id]);
            } else {
                $version->update(['note' => $v['note'] ?? null]);
                $version->items()->delete();
            }
            $renamed = [];
            foreach ($rows as $pos => $r) {
                if ($r['id']) {
                    $partner = CalcPartner::findOrFail($r['id']);
                    if ($partner->name !== $r['name']) {
                        $renamed[] = $partner->name.' → '.$r['name'];
                        $partner->update(['name' => $r['name']]);
                    }
                } else {
                    $partner = CalcPartner::create(['name' => $r['name']]);
                }
                $version->items()->create(['partner_id' => $partner->id, 'name' => $r['name'], 'pct' => $r['pct'], 'position' => $pos]);
            }

            $this->syncRemovedPartners();

            $after = $this->versionPayload($version->fresh('items'));
            $total = array_sum(array_column($rows, 'pct'));
            $this->audit(null, null, $before ? 'partners_replaced' : 'partners_saved',
                'Partner percentages effective from '.Calculation::monthName($v['effective_from']).' '.($before ? 'replaced' : 'saved').' (total '.Calculation::pctStr($total).'%)'
                .($renamed ? '; renamed '.implode(', ', $renamed) : ''),
                ['before' => $before, 'after' => $after], $user);
        });

        $total = array_sum(array_column($rows, 'pct'));

        return response()->json([
            ...$this->partnersPayload(),
            'message' => $total === Calculation::PCT_100
                ? 'Partner percentages saved, effective from '.Calculation::monthName($v['effective_from']).'. Draft calculations from that month use them; finalized months are unchanged.'
                : 'Saved, but the percentages total '.Calculation::pctStr($total).'%: they must total exactly 100% before a calculation can be finalized.',
        ]);
    }

    /**
     * What deleting one partner-percentage set (one effective month) would do: finalized calculations are never touched
     * (they keep their frozen snapshot); draft calculations that use this set (and have no month-only percentages) fall
     * back to the previous set. Deletion is refused when such a draft would be left with no partner percentages at all.
     */
    public function deletePartnersImpact(int $id): JsonResponse
    {
        return response()->json(['data' => $this->deleteImpact(CalcPartnerVersion::with('items')->findOrFail($id))]);
    }

    public function deletePartners(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['confirm_drafts' => ['sometimes', 'boolean']]);
        $user = $this->user();
        $result = DB::transaction(function () use ($id, $v, $user) {
            $version = CalcPartnerVersion::with('items')->lockForUpdate()->findOrFail($id);
            $impact = $this->deleteImpact($version);
            if ($impact['blocked']) {
                return response()->json(['message' => $impact['blocked'], 'impact' => $impact], 422);
            }
            if ($impact['drafts'] && empty($v['confirm_drafts'])) {
                return response()->json(['message' => count($impact['drafts']).' draft calculation(s) use these percentages. Confirm how they will change before deleting.', 'impact' => $impact], 409);
            }

            $deleted = $this->versionPayload($version);
            $month = Calculation::monthName($version->effective_from);
            $alloc = implode(', ', array_map(fn ($i) => $i['name'].' '.Calculation::pctStr($i['pct']).'%', $deleted['items']));
            $fallback = $impact['fallback_effective_from'] ? Calculation::monthName($impact['fallback_effective_from']) : null;

            $version->items()->delete();
            $version->delete();
            $this->syncRemovedPartners();

            foreach ($impact['drafts'] as $d) {
                $this->audit($d['project_id'], $d['month_id'], 'partners_fallback',
                    "Partner percentages effective from $month were deleted; this draft now uses the set effective from $fallback: "
                    .implode(', ', array_map(fn ($p) => $p['name'].' '.($p['pct_before'] === null ? '—' : Calculation::pctStr($p['pct_before']).'%').' → '
                        .($p['pct_after'] === null ? '—' : Calculation::pctStr($p['pct_after']).'%'), $d['partners']))
                    .' (final payout '.Calculation::inr($d['final_before']).' → '.Calculation::inr($d['final_after']).')',
                    ['deleted_effective_from' => $deleted['effective_from'], 'now_effective_from' => $impact['fallback_effective_from'],
                        'final_before' => $d['final_before'], 'final_after' => $d['final_after'], 'partners' => $d['partners']], $user);
            }
            $this->audit(null, null, 'partners_deleted',
                "Partner percentage configuration deleted: effective from $month ($alloc; total ".Calculation::pctStr($deleted['total']).'%)'
                .($impact['drafts'] ? '; '.count($impact['drafts'])." draft calculation(s) now use the set effective from $fallback" : '; no draft calculations affected')
                .($impact['finalized_count'] ? '; '.$impact['finalized_count'].' finalized calculation(s) unchanged' : ''),
                ['deleted' => $deleted, 'draft_impact' => $impact['drafts'], 'fallback_effective_from' => $impact['fallback_effective_from'],
                    'finalized_unchanged' => $impact['finalized_count'], 'deleted_by' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]], $user);

            return $month;
        });
        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([...$this->partnersPayload(), 'message' => "Partner percentages effective from $result deleted. Other months, partners, projects and finalized calculations are unchanged."]);
    }

    /** @return array{version: array, fallback_effective_from: ?string, drafts: list<array>, finalized_count: int, blocked: ?string} */
    private function deleteImpact(CalcPartnerVersion $version): array
    {
        $fallback = CalcPartnerVersion::with('items')->where('effective_from', '<', $version->effective_from)->orderByDesc('effective_from')->first();
        $fallbackPartners = $fallback ? $fallback->items->map(fn ($i) => ['partner_id' => $i->partner_id, 'name' => $i->name, 'pct' => $i->pct])->all() : null;

        $drafts = [];
        $months = CalcMonth::where('status', 'draft')->where('month', '>=', $version->effective_from)->orderBy('month')->get();
        foreach ($months as $m) {
            if ($m->partner_override) {
                continue;   // month-only percentages: not affected
            }
            if ($this->versionFor($m->month)?->id !== $version->id) {
                continue;   // a later set applies to this month
            }
            [$partners] = $this->partnersFor($m);
            $remaining = $this->remainingBefore($m);
            $before = Calculation::compute($this->inputs($m), $partners, $remaining);
            $after = Calculation::compute($this->inputs($m), $fallbackPartners, $remaining);
            $drafts[] = ['month_id' => $m->id, 'project_id' => $m->project_id, 'project_name' => CalcProject::with('order')->find($m->project_id)?->displayName(),
                'month' => $m->month, 'final_before' => $before['totals']['final'], 'final_after' => $after['totals']['final'],
                'pct_total_after' => $after['totals']['pct'], 'partners' => $this->partnerChanges($before['partners'], $after['partners'])];
        }

        $finalized = CalcMonth::where('status', 'final')->get()->filter(fn ($m) => ($m->snapshot['partner_source']['type'] ?? null) === 'version'
            && ($m->snapshot['partner_source']['effective_from'] ?? null) === $version->effective_from)->count();

        $blocked = null;
        if ($drafts && ! $fallback) {
            $blocked = count($drafts).' draft calculation(s) use only these percentages and no earlier set exists: deleting it would leave them with no partner percentages. '
                .'Save a percentage set effective from an earlier month first, or give those drafts month-only percentages.';
        }

        return ['version' => $this->versionPayload($version), 'fallback_effective_from' => $fallback?->effective_from,
            'drafts' => $drafts, 'finalized_count' => $finalized, 'blocked' => $blocked];
    }

    /** Each partner's percentage and final amount before → after (null where the partner is not in that set). */
    private function partnerChanges(array $before, array $after): array
    {
        $rows = [];
        foreach ([[$before, 'before'], [$after, 'after']] as [$list, $side]) {
            foreach ($list as $p) {
                $rows[$p['partner_id']] ??= ['partner_id' => $p['partner_id'], 'name' => $p['name'], 'pct_before' => null, 'pct_after' => null, 'final_before' => null, 'final_after' => null];
                $rows[$p['partner_id']]['pct_'.$side] = $p['pct'];
                $rows[$p['partner_id']]['final_'.$side] = $p['final'];
                if ($side === 'after') {
                    $rows[$p['partner_id']]['name'] = $p['name'];
                }
            }
        }

        return array_values($rows);
    }

    /** A partner absent from the latest percentage set is shown as removed (its history is kept). */
    private function syncRemovedPartners(): void
    {
        $latest = CalcPartnerVersion::with('items')->orderByDesc('effective_from')->first();
        $active = $latest ? $latest->items->pluck('partner_id')->all() : [];
        CalcPartner::whereNotIn('id', $active)->whereNull('removed_at')->update(['removed_at' => now()]);
        CalcPartner::whereIn('id', $active)->update(['removed_at' => null]);
    }

    /* ----------------------------------------------------------------- projects */

    public function projects(): JsonResponse
    {
        // Only calculations of Analytics projects (Customer & Orders); there are no independent projects.
        $projects = CalcProject::with(['months', 'order'])->whereNotNull('order_id')->orderByDesc('updated_at')->orderByDesc('id')->get();

        return response()->json(['data' => $projects->map(fn ($p) => $this->projectSummary($p))->all()]);
    }

    /**
     * The Analytics projects (Customer & Orders records), newest first, with the calculation already started for
     * each (calc_project_id) — so a project created in Analytics is offered here straight away. Read only.
     */
    public function analyticsProjects(): JsonResponse
    {
        $started = CalcProject::whereNotNull('order_id')->pluck('id', 'order_id');
        $rows = Order::orderByDesc('id')->limit(5000)->get(['id', 'code', 'customer', 'project', 'confirmed', 'statuses'])
            ->map(fn (Order $o) => [
                'order_id' => $o->id, 'code' => $o->code, 'customer' => (string) $o->customer, 'project' => (string) $o->project,
                'confirmed' => $o->confirmed?->format('Y-m-d'), 'start_month' => $o->confirmed?->format('Y-m') ?? now()->format('Y-m'),
                'status' => \App\Support\OrderManagement::normaliseStatuses($o->statuses ?? [])['comm'] ?? null,
                'calc_project_id' => $started[$o->id] ?? null,
            ])->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Start the calculation for an Analytics project (no manual project entry). One calculation per project:
     * if it already has one, nothing is created and its id is returned with 409.
     */
    public function storeProject(Request $request): JsonResponse
    {
        $v = $request->validate([
            'order_code' => ['required', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['order_code.required' => 'Choose a project from Analytics to start its calculation.']);
        $order = Order::where('code', $v['order_code'])->first();
        if (! $order) {
            throw ValidationException::withMessages(['order_code' => 'That project was not found in Analytics. Refresh the list and choose again.']);
        }
        $existing = fn () => CalcProject::where('order_id', $order->id)->value('id');
        if ($id = $existing()) {
            return response()->json(['message' => 'This project already has a calculation. It has been opened instead.', 'project_id' => $id], 409);
        }
        $fields = [
            // The months follow Analytics: the calculation starts in the project's confirmed month (2026-12-02).
            'name' => mb_substr((string) $order->project, 0, 150), 'reference' => $order->code,
            'start_month' => $order->confirmed?->format('Y-m') ?? $this->currentMonth(),
            'notes' => isset($v['notes']) && trim($v['notes']) !== '' ? trim($v['notes']) : null,
        ];
        $user = $this->user();
        try {
            $project = DB::transaction(function () use ($fields, $order, $user) {
                $p = new CalcProject([...$fields, 'created_by' => $user->id]);
                $p->order_id = $order->id;
                $p->save();
                $this->audit($p->id, null, 'project_created', 'Calculation started for '.$order->code.' — '.$order->project.' ('.$order->customer.'), starts '.Calculation::monthName($p->start_month),
                    ['after' => ['order' => $order->code, 'project' => $order->project, 'customer' => $order->customer, 'start_month' => $p->start_month]], $user);

                return $p;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Started by someone else a moment ago (unique calc_projects.order_id).
            return response()->json(['message' => 'This project already has a calculation. It has been opened instead.', 'project_id' => $existing()], 409);
        }

        return response()->json(['data' => $this->projectDetail($project->fresh(['months', 'order'])), 'message' => 'Calculation started for '.$order->code.'.'], 201);
    }

    /** Only calculations of Analytics projects are shown or changed (2026-12-02: no independent projects). */
    private function linkedProject(int $id, array $with): CalcProject
    {
        return CalcProject::with($with)->whereNotNull('order_id')->findOrFail($id);
    }

    public function showProject(int $id): JsonResponse
    {
        return response()->json(['data' => $this->projectDetail($this->linkedProject($id, ['months', 'order.receipts']))]);
    }

    public function updateProject(Request $request, int $id): JsonResponse
    {
        $project = $this->linkedProject($id, ['months', 'order']);
        // Name, reference and start month (the confirmed month) come from Analytics; only the notes change here.
        $in = $request->validate(['notes' => ['nullable', 'string', 'max:1000']]);
        $v = ['name' => $project->name, 'reference' => $project->reference, 'start_month' => $project->start_month,
            'notes' => isset($in['notes']) && trim($in['notes']) !== '' ? trim($in['notes']) : null];
        $before = $project->only(['name', 'reference', 'start_month', 'notes']);
        $changes = array_filter($v, fn ($val, $k) => ($before[$k] ?? null) !== $val, ARRAY_FILTER_USE_BOTH);
        if ($changes) {
            $user = $this->user();
            DB::transaction(function () use ($project, $v, $before, $changes, $user) {
                $project->update($v);
                $this->audit($project->id, null, 'project_updated', 'Project details changed: '.implode(', ', array_keys($changes)),
                    ['before' => array_intersect_key($before, $changes), 'after' => $changes], $user);
            });
        }

        return response()->json(['data' => $this->projectDetail($project->fresh(['months', 'order'])), 'message' => $changes ? 'Project saved.' : 'No changes.']);
    }

    /* ----------------------------------------------------------------- months */

    public function storeMonth(Request $request, int $id): JsonResponse
    {
        $project = $this->linkedProject($id, ['months', 'order.receipts']);
        $v = $request->validate(['month' => ['required', 'string', 'regex:'.Calculation::MONTH_RE]]);
        // Only the project's Analytics months (confirmed month → current month).
        if (! in_array($v['month'], array_column($this->analyticsMonths($project), 'month'), true)) {
            throw ValidationException::withMessages(['month' => 'Choose one of this project’s Analytics months ('.Calculation::monthName($project->order->confirmed?->format('Y-m') ?? $project->start_month).' to '.Calculation::monthName($this->currentMonth()).').']);
        }
        if ($v['month'] < $project->start_month) {
            throw ValidationException::withMessages(['month' => 'This project starts in '.Calculation::monthName($project->start_month).'.']);
        }
        if ($project->months->firstWhere('month', $v['month'])) {
            throw ValidationException::withMessages(['month' => 'This project already has a calculation for '.Calculation::monthName($v['month']).'.']);
        }

        // Carry forward from this project's own previous month only (never from another project).
        $prev = $project->months->filter(fn ($m) => $m->month < $v['month'])->last();
        $fields = ['project_id' => $project->id, 'month' => $v['month'], 'deduction_pct' => Calculation::DEFAULT_DEDUCTION];
        if ($prev) {
            $src = $prev->isFinal() ? $this->inputsFromSnapshot($prev) : $prev->only(['sft_centi', 'rate_paise', 'sold_paise', 'sold_manual', 'unrecovered_paise', 'deduction_pct']);
            $fields = [...$fields, ...array_intersect_key($src, array_flip(['sft_centi', 'rate_paise', 'sold_paise', 'sold_manual', 'unrecovered_paise', 'deduction_pct']))];
        }
        $user = $this->user();
        $month = DB::transaction(function () use ($fields, $project, $prev, $user) {
            $m = CalcMonth::create([...$fields, 'status' => 'draft', 'created_by' => $user->id, 'updated_by' => $user->id]);
            $project->touch();
            $this->audit($project->id, $m->id, 'month_created', 'Calculation for '.Calculation::monthName($m->month).' added'.($prev ? ' (carried forward from '.Calculation::monthName($prev->month).')' : ''), null, $user);

            return $m;
        });

        return response()->json(['data' => $this->monthDetail($month->fresh()), 'message' => 'Calculation for '.Calculation::monthName($month->month).' added as a draft.'], 201);
    }

    public function showMonth(int $id): JsonResponse
    {
        return response()->json(['data' => $this->monthDetail(CalcMonth::findOrFail($id))]);
    }

    public function updateMonth(Request $request, int $id): JsonResponse
    {
        $month = CalcMonth::findOrFail($id);
        if ($month->isFinal()) {
            return response()->json(['message' => 'This calculation is finalized. Reopen it (with a reason) before changing it.'], 409);
        }
        $v = $request->validate([
            'sft' => ['nullable', 'string', 'max:20'], 'rate' => ['nullable', 'string', 'max:20'],
            'sold' => ['nullable', 'string', 'max:20'], 'sold_manual' => ['required', 'boolean'],
            'received' => ['nullable', 'string', 'max:20'], 'unrecovered' => ['nullable', 'string', 'max:20'],
            'profit_pct' => ['nullable', 'string', 'max:12'], 'profit_manual' => ['required', 'boolean'],
            'deduction_pct' => ['required', 'string', 'max:12'], 'notes' => ['nullable', 'string', 'max:1000'],
            'partner_override' => ['nullable', 'array', 'max:50'],
            'partner_override.*.partner_id' => ['required', 'integer'],
            'partner_override.*.pct' => ['required', 'string', 'max:12'],
        ]);

        $sft = Calculation::scaled($v['sft'] ?? null, 2, Calculation::MONEY_RE, 'sft');
        if ($sft !== null && $sft > Calculation::MAX_SFT_CENTI) {
            throw ValidationException::withMessages(['sft' => 'SFT is too large (maximum 10,00,000).']);
        }
        $rate = Calculation::money($v['rate'] ?? null, 'rate');
        if ($rate !== null && $rate > Calculation::MAX_RATE_PAISE) {
            throw ValidationException::withMessages(['rate' => 'Rate is too large (maximum ₹1,00,000 per SFT).']);
        }
        $deduction = Calculation::pct($v['deduction_pct'], 'deduction_pct');
        if ($deduction === null) {
            throw ValidationException::withMessages(['deduction_pct' => 'Enter the deduction percentage.']);
        }

        $override = null;
        if (! empty($v['partner_override'])) {
            $override = [];
            foreach ($v['partner_override'] as $i => $o) {
                $partner = CalcPartner::find($o['partner_id']);
                if (! $partner || in_array($partner->id, array_column($override, 'partner_id'), true)) {
                    throw ValidationException::withMessages(["partner_override.$i.partner_id" => 'Unknown or repeated partner.']);
                }
                $pct = Calculation::pct($o['pct'], "partner_override.$i.pct");
                $override[] = ['partner_id' => $partner->id, 'name' => $this->partnerName($partner->id, $month->month) ?? $partner->name, 'pct' => $pct ?? 0];
            }
        }

        $new = [
            'sft_centi' => $sft, 'rate_paise' => $rate,
            'sold_manual' => (bool) $v['sold_manual'],
            'sold_paise' => $v['sold_manual'] ? Calculation::money($v['sold'] ?? null, 'sold') : null,
            'received_paise' => Calculation::money($v['received'] ?? null, 'received'),
            'unrecovered_paise' => Calculation::money($v['unrecovered'] ?? null, 'unrecovered'),
            'profit_manual' => (bool) $v['profit_manual'],
            'profit_pct' => $v['profit_manual'] ? Calculation::pct($v['profit_pct'] ?? null, 'profit_pct') : null,
            'deduction_pct' => $deduction,
            'partner_override' => $override,
            'notes' => isset($v['notes']) && trim($v['notes']) !== '' ? trim($v['notes']) : null,
        ];

        $before = $this->inputStrings($month->only(array_keys($new)));
        $after = $this->inputStrings($new);
        $changed = array_keys(array_filter($after, fn ($val, $k) => $before[$k] !== $val, ARRAY_FILTER_USE_BOTH));
        if (! $changed) {
            return response()->json(['data' => $this->monthDetail($month), 'message' => 'No changes to save.']);
        }

        $user = $this->user();
        DB::transaction(function () use ($month, $new, $before, $after, $changed, $user) {
            $month->update([...$new, 'updated_by' => $user->id]);
            $month->project()->first()?->touch();
            $this->audit($month->project_id, $month->id, 'month_saved', 'Calculation for '.Calculation::monthName($month->month).' saved: '.implode(', ', array_map(fn ($k) => Calculation::LABELS[$k] ?? $k, $changed)),
                ['before' => array_intersect_key($before, array_flip($changed)), 'after' => array_intersect_key($after, array_flip($changed))], $user);
        });

        return response()->json(['data' => $this->monthDetail($month->fresh()), 'message' => 'Calculation for '.Calculation::monthName($month->month).' saved (draft).']);
    }

    public function finalizeMonth(int $id): JsonResponse
    {
        $month = CalcMonth::findOrFail($id);
        if ($month->isFinal()) {
            return response()->json(['message' => 'This calculation is already finalized.'], 409);
        }
        [$partners, $source] = $this->partnersFor($month);
        $result = Calculation::compute($this->inputs($month), $partners, $this->remainingBefore($month));
        if ($result['problems']) {
            return response()->json(['message' => 'This calculation cannot be finalized yet.', 'problems' => $result['problems']], 422);
        }

        $user = $this->user();
        DB::transaction(function () use ($month, $partners, $source, $result, $user) {
            $month->update([
                'status' => 'final', 'finalized_at' => now(), 'finalized_by' => $user->id, 'updated_by' => $user->id,
                'snapshot' => [
                    'inputs' => $this->inputStrings($month->only(['sft_centi', 'rate_paise', 'sold_paise', 'sold_manual', 'received_paise', 'unrecovered_paise', 'profit_pct', 'profit_manual', 'deduction_pct', 'partner_override', 'notes'])),
                    'raw' => $this->inputs($month),
                    'partners' => $partners,
                    'partner_source' => $source,
                    'result' => $result,
                    'finalized_by_name' => $user->name,
                ],
            ]);
            $month->project()->first()?->touch();
            $this->audit($month->project_id, $month->id, 'finalized',
                'Calculation for '.Calculation::monthName($month->month).' finalized: profit '.$this->rupees($result['profit']).', final partner payout '.$this->rupees($result['totals']['final']), null, $user);
        });

        return response()->json(['data' => $this->monthDetail($month->fresh()), 'message' => 'Calculation for '.Calculation::monthName($month->month).' finalized. Its values are now locked.']);
    }

    public function reopenMonth(Request $request, int $id): JsonResponse
    {
        $month = CalcMonth::findOrFail($id);
        if (! $month->isFinal()) {
            return response()->json(['message' => 'This calculation is not finalized.'], 409);
        }
        $v = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $user = $this->user();
        DB::transaction(function () use ($month, $v, $user) {
            $snap = $month->snapshot ?? [];
            // Keep the finalized partner percentages so reopening never changes values silently.
            $override = array_map(fn ($p) => ['partner_id' => $p['partner_id'], 'name' => $p['name'], 'pct' => $p['pct']], $snap['partners'] ?? []);
            $month->update(['status' => 'draft', 'snapshot' => null, 'finalized_at' => null, 'finalized_by' => null,
                'partner_override' => $override ?: null, 'updated_by' => $user->id]);
            $month->project()->first()?->touch();
            $this->audit($month->project_id, $month->id, 'reopened', 'Calculation for '.Calculation::monthName($month->month).' reopened: '.trim($v['reason']),
                ['reason' => trim($v['reason']), 'finalized_snapshot' => $snap], $user);
        });

        return response()->json(['data' => $this->monthDetail($month->fresh()), 'message' => 'Calculation for '.Calculation::monthName($month->month).' reopened as a draft. It keeps its finalized partner percentages until you change them.']);
    }

    /* ----------------------------------------------------------------- helpers */

    private function user(): User
    {
        return auth('api')->user();
    }

    /** Business time zone for "this month" and Analytics dates. */
    private const TZ = 'Asia/Kolkata';

    private function currentMonth(): string
    {
        return now(self::TZ)->format('Y-m');
    }

    /**
     * A linked project's Analytics months: from its confirmed month to the current month. Each month carries what
     * Analytics recorded in it — net receipts (payments − refunds), and whether it is the confirmed / installation /
     * completion month — and the calculation already made for it (month_id). Read only.
     *
     * @return list<array{month: string, receipts: int, confirmed: bool, installation: bool, completed: bool, month_id: ?int, status: ?string}>
     */
    private function analyticsMonths(CalcProject $p): array
    {
        $o = $p->order;
        if (! $o || ! $o->confirmed) {
            return [];
        }
        $byMonth = [];
        foreach ($o->receipts as $r) {
            if ($r->date) {
                $k = $r->date->format('Y-m');
                $byMonth[$k] = ($byMonth[$k] ?? 0) + (int) round(((string) $r->kind === 'refund' ? -1 : 1) * (float) $r->amount * 100);
            }
        }
        $calc = $p->months->keyBy('month');
        $inst = $o->installation_date?->format('Y-m');
        $done = $o->completed_at?->setTimezone(self::TZ)->format('Y-m');
        $out = [];
        for ($m = $o->confirmed->format('Y-m'), $end = $this->currentMonth(); $m <= $end; $m = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $m)->addMonth()->format('Y-m')) {
            $out[] = ['month' => $m, 'receipts' => $byMonth[$m] ?? 0, 'confirmed' => $m === $o->confirmed->format('Y-m'),
                'installation' => $m === $inst, 'completed' => $m === $done,
                'month_id' => $calc->get($m)?->id, 'status' => $calc->get($m)?->status];
        }

        return $out;
    }

    private function audit(?int $projectId, ?int $monthId, string $action, string $summary, ?array $changes, User $user): void
    {
        CalcAudit::create(['project_id' => $projectId, 'month_id' => $monthId, 'action' => $action, 'summary' => mb_substr($summary, 0, 500),
            'changes' => $changes, 'user_id' => $user->id, 'user_name' => $user->name, 'user_email' => $user->email]);
    }

    private function rupees(?int $paise): string
    {
        return Calculation::inr($paise);
    }

    /** The partner version that applies to a month (latest effective_from on or before it). */
    private function versionFor(string $month): ?CalcPartnerVersion
    {
        return CalcPartnerVersion::with('items')->where('effective_from', '<=', $month)->orderByDesc('effective_from')->first();
    }

    private function partnerName(int $partnerId, string $month): ?string
    {
        return $this->versionFor($month)?->items->firstWhere('partner_id', $partnerId)?->name;
    }

    /** @return array{0: list<array{partner_id:int,name:string,pct:int}>|null, 1: array} */
    private function partnersFor(CalcMonth $m): array
    {
        if ($m->partner_override) {
            return [array_map(fn ($p) => ['partner_id' => (int) $p['partner_id'], 'name' => (string) $p['name'], 'pct' => (int) $p['pct']], $m->partner_override), ['type' => 'override']];
        }
        $v = $this->versionFor($m->month);
        if (! $v) {
            return [null, ['type' => 'none']];
        }

        return [$v->items->map(fn ($i) => ['partner_id' => $i->partner_id, 'name' => $i->name, 'pct' => $i->pct])->all(),
            ['type' => 'version', 'effective_from' => $v->effective_from]];
    }

    private function inputs(CalcMonth $m): array
    {
        return [
            'sft_centi' => $m->sft_centi, 'rate_paise' => $m->rate_paise, 'sold_paise' => $m->sold_paise,
            'sold_manual' => (bool) $m->sold_manual, 'received_paise' => $m->received_paise,
            'unrecovered_paise' => $m->unrecovered_paise, 'profit_pct' => $m->profit_pct,
            'profit_manual' => (bool) $m->profit_manual, 'deduction_pct' => (int) $m->deduction_pct,
        ];
    }

    private function inputsFromSnapshot(CalcMonth $m): array
    {
        return $m->snapshot['raw'] ?? $this->inputs($m);
    }

    /** Stored integers → the strings the page shows and edits. */
    private function inputStrings(array $a): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            $out[$k] = match ($k) {
                'sft_centi' => Calculation::unscale($v, 2, true),
                'rate_paise', 'sold_paise', 'received_paise', 'unrecovered_paise' => Calculation::moneyStr($v),
                'profit_pct', 'deduction_pct' => Calculation::pctStr($v),
                'sold_manual', 'profit_manual' => (bool) $v,
                'partner_override' => $v ? array_map(fn ($p) => ['partner_id' => (int) $p['partner_id'], 'name' => $p['name'], 'pct' => Calculation::pctStr((int) $p['pct'])], $v) : null,
                default => $v,
            };
        }

        return $out;
    }

    /** 100% − the profit % of this project's earlier months (each month's own, finalized or draft). */
    private function remainingBefore(CalcMonth $m): int
    {
        $used = 0;
        foreach (CalcMonth::where('project_id', $m->project_id)->where('month', '<', $m->month)->orderBy('month')->get() as $e) {
            $used += $this->resultOf($e, null)['profit_pct'] ?? 0;
        }

        return Calculation::PCT_100 - $used;
    }

    private function resultOf(CalcMonth $m, ?int $remainingBefore): array
    {
        if ($m->isFinal() && isset($m->snapshot['result'])) {
            return $m->snapshot['result'];
        }
        [$partners] = $this->partnersFor($m);

        return Calculation::compute($this->inputs($m), $partners, $remainingBefore);
    }

    private function monthDetail(CalcMonth $m): array
    {
        $final = $m->isFinal() && $m->snapshot;
        if ($final) {
            $inputs = $m->snapshot['inputs'];
            $partners = $m->snapshot['partners'];
            $source = $m->snapshot['partner_source'];
            $result = $m->snapshot['result'];
        } else {
            $inputs = $this->inputStrings($m->only(['sft_centi', 'rate_paise', 'sold_paise', 'sold_manual', 'received_paise', 'unrecovered_paise', 'profit_pct', 'profit_manual', 'deduction_pct', 'partner_override', 'notes']));
            [$partners, $source] = $this->partnersFor($m);
            $result = Calculation::compute($this->inputs($m), $partners, $this->remainingBefore($m));
        }
        $version = $this->versionFor($m->month);
        $prev = CalcMonth::where('project_id', $m->project_id)->where('month', '<', $m->month)->orderByDesc('month')->first();
        $prevResult = $prev ? $this->resultOf($prev, null) : null;
        $project = CalcProject::find($m->project_id);

        return [
            'id' => $m->id,
            'project_id' => $m->project_id,
            'project_name' => $project?->displayName(),
            'month' => $m->month,
            'status' => $m->status,
            'finalized_at' => $m->finalized_at?->toIso8601String(),
            'finalized_by_name' => $final ? ($m->snapshot['finalized_by_name'] ?? null) : null,
            'updated_at' => $m->updated_at?->toIso8601String(),
            'inputs' => $inputs,
            'partners' => $partners,
            'partner_source' => $source,
            'version_partners' => $version ? $version->items->map(fn ($i) => ['partner_id' => $i->partner_id, 'name' => $i->name, 'pct' => $i->pct])->all() : null,
            'version_effective_from' => $version?->effective_from,
            'result' => $result,
            'remaining_before' => $final ? ($result['remaining_before'] ?? null) : $this->remainingBefore($m),
            'previous' => $prev ? [
                'id' => $prev->id, 'month' => $prev->month, 'status' => $prev->status,
                'unrecovered' => $prevResult['unrecovered'] ?? null, 'profit_pct' => $prevResult['profit_pct'] ?? null,
                'final_total' => $prevResult['totals']['final'] ?? null,
            ] : null,
            'audit' => CalcAudit::where('month_id', $m->id)->orderByDesc('id')->limit(100)->get()
                ->map(fn ($a) => $this->auditPayload($a))->all(),
        ];
    }

    private function projectSummary(CalcProject $p): array
    {
        $used = 0;
        $paid = 0;
        $last = null;
        foreach ($p->months as $m) {
            $r = $this->resultOf($m, null);
            $used += $r['profit_pct'] ?? 0;
            if ($m->isFinal()) {
                $paid += $r['totals']['final'] ?? 0;
            }
            $last = $m;
        }

        return [
            'id' => $p->id, 'name' => $p->displayName(), 'reference' => $p->order?->code ?? $p->reference, 'start_month' => $p->start_month, 'notes' => $p->notes,
            // The Analytics project this calculation belongs to (null: an older project not linked yet).
            'order' => $p->order ? ['order_id' => $p->order->id, 'code' => $p->order->code, 'customer' => (string) $p->order->customer, 'project' => (string) $p->order->project,
                'confirmed' => $p->order->confirmed?->format('Y-m-d')] : null,
            'months_count' => $p->months->count(),
            'drafts' => $p->months->where('status', 'draft')->count(),
            'latest_month' => $last?->month, 'latest_status' => $last?->status,
            'remaining_pct' => Calculation::PCT_100 - $used,
            'final_payout_total' => $paid,
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }

    private function projectDetail(CalcProject $p): array
    {
        $used = 0;
        $months = [];
        foreach ($p->months as $m) {
            $r = $this->resultOf($m, Calculation::PCT_100 - $used);
            $months[] = [
                'id' => $m->id, 'month' => $m->month, 'status' => $m->status,
                'sold' => $r['sold'], 'received' => $r['received'], 'unrecovered' => $r['unrecovered'],
                'profit_pct' => $r['profit_pct'], 'profit' => $r['profit'],
                'gross' => $r['totals']['gross'] ?? null, 'deduction' => $r['totals']['deduction'] ?? null, 'final' => $r['totals']['final'] ?? null,
                'remaining_after' => Calculation::PCT_100 - $used - ($r['profit_pct'] ?? 0),
                'problems' => count($r['problems']),
            ];
            $used += $r['profit_pct'] ?? 0;
        }

        return [
            ...$this->projectSummary($p),
            // Linked projects: the Analytics months to choose from, with what Analytics recorded in each (read only;
            // nothing is filled into a calculation). Null for an older unlinked project.
            'analytics' => $p->order ? [
                'confirmed' => $p->order->confirmed?->format('Y-m-d'),
                'installation_date' => $p->order->installation_date?->format('Y-m-d'),
                'completed_at' => $p->order->completed_at?->setTimezone(self::TZ)->format('Y-m-d'),
                'months' => $this->analyticsMonths($p),
            ] : null,
            'months' => $months,
            'audit' => CalcAudit::where('project_id', $p->id)->orderByDesc('id')->limit(200)->get()
                ->map(fn ($a) => $this->auditPayload($a))->all(),
        ];
    }

    private function auditPayload(CalcAudit $a): array
    {
        return ['id' => $a->id, 'action' => $a->action, 'summary' => $a->summary, 'user_name' => $a->user_name, 'user_email' => $a->user_email,
            'at' => $a->created_at?->toIso8601String(), 'month_id' => $a->month_id];
    }

    private function versionPayload(CalcPartnerVersion $v): array
    {
        $items = $v->items->map(fn ($i) => ['partner_id' => $i->partner_id, 'name' => $i->name, 'pct' => $i->pct])->values()->all();

        return ['id' => $v->id, 'effective_from' => $v->effective_from, 'note' => $v->note,
            'total' => array_sum(array_column($items, 'pct')), 'items' => $items,
            'created_at' => $v->created_at?->toIso8601String()];
    }

    private function partnersPayload(): array
    {
        $versions = CalcPartnerVersion::with('items')->orderByDesc('effective_from')->get();
        $current = $this->versionFor(now()->format('Y-m'));

        return [
            'versions' => $versions->map(fn ($v) => $this->versionPayload($v))->all(),
            'current_effective_from' => $current?->effective_from,
            'partners' => CalcPartner::orderBy('id')->get()->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'removed' => $p->removed_at !== null])->all(),
            'current_month' => now()->format('Y-m'),
            'audit' => CalcAudit::whereNull('project_id')->orderByDesc('id')->limit(50)->get()->map(fn ($a) => $this->auditPayload($a))->all(),
        ];
    }
}
