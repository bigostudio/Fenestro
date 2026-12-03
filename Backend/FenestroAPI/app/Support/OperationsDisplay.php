<?php

namespace App\Support;

use App\Models\ActionHub\Action;
use App\Models\OrderManagement\InventoryProfile;
use App\Models\OrderManagement\InventoryUsage;
use App\Models\OrderManagement\Order;
use Illuminate\Support\Collection;

/**
 * Prestige Ventures – Operations Dashboard (TV display, /dashboard/display). Read-only. Three slides:
 *
 *  1. Production Readiness & Control — every active project (PROJ STATUS COMM not a completion value) as a
 *     row, its CNS statuses as columns, and its stock alerts. Colours are the CNS board's own rules: a status
 *     is green when it is done (PROJ STATUS COMM: within its 4-day period), red otherwise; the project's
 *     red / orange / green is CnsDashboard's classification (red = communication overdue, orange = readiness
 *     pending, green = nothing to act on). Stock alert = a profile at zero or below still used by the project.
 *  2. Action Hub — every open action (On Track, Get Ready, Delayed — the statuses after ActionHub::refresh(),
 *     exactly as the Action Hub page shows them) with KPI counts per action type. Customer numbers are
 *     partly masked (public screen).
 *  3. Inventory — project requirements (each active project's material usage) and the stock position of
 *     every material they need (and of any profile at zero or below), with the Inventory module's own figures:
 *     current stock = InventoryProfile::currentStock(); for the active projects' requirement R,
 *     available = max(0, current + R), shortage = R − available (the Inventory → Projects filter's maths).
 *
 * Money, receivables, e-mail addresses and admin user names are never included.
 */
class OperationsDisplay
{
    public static function build(): array
    {
        $d = CnsDashboard::build(); // also refreshes Action Hub's automatic statuses, as opening Action Hub does
        $active = Order::with('receipts')->orderByDesc('id')->get()->reject(fn (Order $o) => $o->isCompleted())->values();
        $profiles = InventoryProfile::with('usages')->orderBy('code')->get();

        return [
            'generated_at' => $d['generated_at'],
            'readiness' => self::readiness($d, $active, $profiles),
            'action_hub' => self::actionHub($d),
            'inventory' => self::inventory($active, $profiles),
        ];
    }

    // ── Slide 1 ─────────────────────────────────────────────────────────────

    private static function readiness(array $d, Collection $active, Collection $profiles): array
    {
        $statuses = OrderManagement::statuses();
        $commKey = config('cns.comm_colour.status', 'comm');
        $done = CnsDashboard::doneValues();
        $tone = collect($d['readiness']['red'])->mapWithKeys(fn ($r) => [$r['id'] => 'red'])
            ->merge(collect($d['readiness']['orange'])->mapWithKeys(fn ($r) => [$r['id'] => 'orange']));
        $order = ['red' => 0, 'orange' => 1, 'green' => 2];

        $rows = $active->map(function (Order $o) use ($statuses, $commKey, $done, $tone, $profiles) {
            $values = OrderManagement::normaliseStatuses($o->statuses ?? []);
            $cells = [];
            foreach ($statuses as $key => $s) {
                $value = $values[$key] ?? $s['default'];
                $cells[$key] = [
                    'value' => CnsDashboard::shown($s, $value),
                    'done' => $key === $commKey ? $o->isCommFresh() : isset($done[$value]),
                ];
            }
            $alerts = $profiles->filter(fn (InventoryProfile $p) => $p->currentStock() <= 0
                && $p->usages->contains(fn (InventoryUsage $u) => $u->usage_key === $o->code && (float) $u->qty > 0))
                ->map(fn (InventoryProfile $p) => ['code' => $p->code, 'current_stock' => $p->currentStock()])->values()->all();

            return [
                'id' => $o->code,
                'customer' => OrderManagement::upper($o->customer),
                'project' => OrderManagement::upper($o->project),
                'confirmed' => $o->confirmed?->toDateString(),
                'tone' => $tone[$o->code] ?? 'green',
                'cells' => $cells,
                'stock_alerts' => $alerts,
            ];
        })->sortBy(fn ($r) => [$order[$r['tone']], $r['confirmed'] ?? '', $r['id']])->values();

        return [
            'columns' => collect($statuses)->map(fn ($s, $key) => ['key' => $key, 'label' => $s['label']])->values()->all(),
            'rows' => $rows->all(),
            'red_count' => $d['readiness']['red_count'],
            'orange_count' => $d['readiness']['orange_count'],
            'green_count' => $rows->where('tone', 'green')->count(),
            'total' => $rows->count(),
        ];
    }

    // ── Slide 2 ─────────────────────────────────────────────────────────────

    private static function actionHub(array $d): array
    {
        $types = collect($d['action_hub']['rows'])->map(fn ($r) => ['key' => $r['key'], 'label' => $r['label']]);
        $known = $types->pluck('key')->reject(fn ($k) => $k === 'Other')->all();
        $tone = [ActionHub::DELAYED => 'red', ActionHub::GET_READY => 'orange', ActionHub::ON_TRACK => 'green'];
        $actions = Action::whereIn('status', array_keys($tone))->orderBy('scheduled_at')->orderBy('id')->get();

        $items = $actions->map(fn (Action $a) => [
            'id' => $a->id,
            'ticket_no' => $a->ticket_no,
            'type_key' => in_array($a->action_type, $known, true) ? $a->action_type : 'Other',
            'type' => $a->action_type === 'Other' && $a->action_other ? 'Other: '.$a->action_other : ActionHub::actionLabel($a->action_type),
            'status' => $a->status,
            'tone' => $tone[$a->status],
            'customer' => OrderManagement::upper($a->customer),
            'phone' => self::maskPhone($a->phone),
            'project' => OrderManagement::upper($a->project),
            'activity' => (string) $a->description,
            'assigned_to' => $a->assigned_to,
            'date' => ActionHub::local($a->scheduled_at, 'd M Y'),
            'time' => ActionHub::local($a->scheduled_at, 'h:i A'),
        ])->sortBy(fn ($i) => [['red' => 0, 'orange' => 1, 'green' => 2][$i['tone']]])->values(); // red first, each in due order

        $kpis = $types->map(function (array $t) use ($items) {
            $mine = $items->where('type_key', $t['key']);

            return $t + ['red_count' => $mine->where('tone', 'red')->count(), 'orange_count' => $mine->where('tone', 'orange')->count(), 'green_count' => $mine->where('tone', 'green')->count()];
        })->values();

        return [
            'types' => $kpis->all(),
            'items' => $items->all(),
            'red_count' => $items->where('tone', 'red')->count(),
            'orange_count' => $items->where('tone', 'orange')->count(),
            'green_count' => $items->where('tone', 'green')->count(),
        ];
    }

    /** "9876543210" → "+91 98••••••10": enough to tell customers apart, not a full number on a public screen. */
    public static function maskPhone(?string $phone): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $phone);
        if (strlen($d) === 12 && str_starts_with($d, '91')) {
            $d = substr($d, 2);
        }
        if (strlen($d) !== 10) {
            return $d === '' ? null : str_repeat('•', max(0, strlen($d) - 2)).substr($d, -2);
        }

        return '+91 '.substr($d, 0, 2).'••••••'.substr($d, -2);
    }

    // ── Slide 3 ─────────────────────────────────────────────────────────────

    private static function inventory(Collection $active, Collection $profiles): array
    {
        $byCode = $active->keyBy('code');
        $need = []; // profile code => [order code => qty]  (active projects only; each usage row counted once)
        foreach ($profiles as $p) {
            foreach ($p->usages as $u) {
                if ((float) $u->qty > 0 && $byCode->has($u->usage_key)) {
                    $need[$p->code][$u->usage_key] = round(($need[$p->code][$u->usage_key] ?? 0) + (float) $u->qty, 3);
                }
            }
        }

        $stock = $profiles->filter(fn (InventoryProfile $p) => isset($need[$p->code]) || $p->currentStock() <= 0)
            ->map(function (InventoryProfile $p) use ($need, $byCode) {
                $current = $p->currentStock();
                $required = round(array_sum($need[$p->code] ?? []), 3);
                $available = round(max(0.0, $current + $required), 3);
                $shortage = round(max(0.0, $required - $available), 3);

                return [
                    'code' => $p->code,
                    'item' => (string) $p->item,
                    'unit' => $p->unit,
                    'current_stock' => $current,
                    'required' => $required,
                    'available' => $available,
                    'shortage' => $shortage,
                    // shortage: not enough for the active projects; zero: at zero / negative (nothing left over); ok: covered with stock left
                    'status' => $shortage > 0 ? 'shortage' : ($current <= 0 ? 'zero' : 'ok'),
                    'projects' => collect($need[$p->code] ?? [])->map(fn ($qty, $code) => [
                        'id' => $code, 'customer' => OrderManagement::upper($byCode[$code]->customer), 'qty' => $qty,
                    ])->values()->all(),
                ];
            })
            ->sortBy(fn ($r) => [['shortage' => 0, 'zero' => 1, 'ok' => 2][$r['status']], $r['code']])->values();
        $status = $stock->keyBy('code');

        $projects = $active->filter(fn (Order $o) => collect($need)->contains(fn ($rows) => isset($rows[$o->code])))
            ->map(fn (Order $o) => [
                'id' => $o->code,
                'customer' => OrderManagement::upper($o->customer),
                'project' => OrderManagement::upper($o->project),
                'items' => collect($need)->filter(fn ($rows) => isset($rows[$o->code]))
                    ->map(fn ($rows, $code) => ['code' => $code, 'item' => $status[$code]['item'] ?? '', 'unit' => $status[$code]['unit'] ?? null, 'qty' => $rows[$o->code], 'status' => $status[$code]['status'] ?? 'ok'])
                    ->sortKeys()->values()->all(),
            ])->sortBy('id')->values();

        return [
            'projects' => $projects->all(),
            'stock' => $stock->all(),
            'shortage_count' => $stock->where('status', 'shortage')->count(),
            'zero_count' => $stock->where('status', 'zero')->count(),
            'material_count' => $stock->count(),
        ];
    }
}
