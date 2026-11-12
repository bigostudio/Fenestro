<?php

namespace App\Support;

use App\Models\OrderManagement\InventoryProfile;
use App\Models\OrderManagement\InventoryUsage;
use App\Models\OrderManagement\Order;

/**
 * Prestige Ventures – Operations Dashboard (TV display). Read-only.
 *
 * Built entirely from CnsDashboard::build(), so every red / orange classification is exactly the one the
 * admin CNS Dashboard and the source modules use (Production Readiness, Action Hub with its five types,
 * Inventory, Fenestro Leads). It only adds display details from the same records — when a red project's
 * communication went overdue, and each zero / negative profile's project usage — and it leaves out
 * everything the TV must not show: receivables and all money, phone numbers, e-mail addresses and admin
 * user names.
 */
class OperationsDisplay
{
    public static function build(): array
    {
        $d = CnsDashboard::build();

        // ── Production Readiness & Control ──
        $codes = collect($d['readiness']['red'])->merge($d['readiness']['orange'])->pluck('id')->all();
        $orders = Order::whereIn('code', $codes)->get()->keyBy('code');
        $project = function (array $r) use ($orders) {
            $o = $orders->get($r['id']);
            $until = $o?->commFreshUntil();

            return [
                'id' => $r['id'],
                'customer' => $r['customer'],
                'project' => $r['project'],
                'confirmed' => $r['confirmed'],
                'comm_status' => $r['comm_status'],
                // Red: the 4-day communication period ended at this time (null = never shared).
                'overdue_since' => $o && ! $o->isCommFresh() && $until ? OrderManagement::iso($until) : null,
                'last_comm_change' => $o?->last_comm_change ? OrderManagement::iso($o->last_comm_change) : null,
                'pending' => $r['pending'],
            ];
        };

        // ── Inventory: zero / negative profiles with the projects using them ──
        $profiles = InventoryProfile::with('usages')->whereIn('code', collect($d['inventory']['red'])->pluck('code'))->get()->keyBy('code');
        $usedBy = Order::whereIn('code', $profiles->flatMap(fn ($p) => $p->usages->pluck('usage_key'))->unique())->get(['code', 'customer', 'project'])->keyBy('code');
        $inventory = collect($d['inventory']['red'])->map(function (array $row) use ($profiles, $usedBy) {
            $uses = ($profiles->get($row['code'])?->usages ?? collect())->filter(fn (InventoryUsage $u) => (float) $u->qty > 0);

            return [
                'code' => $row['code'],
                'item' => $row['item'],
                'unit' => $row['unit'],
                'current_stock' => $row['current_stock'],
                'required' => round((float) $uses->sum(fn (InventoryUsage $u) => (float) $u->qty), 3),
                'shortage' => $row['shortage'],
                'projects' => $uses->map(fn (InventoryUsage $u) => [
                    'code' => $u->usage_key,
                    'customer' => OrderManagement::upper($usedBy->get($u->usage_key)?->customer),
                    'project' => OrderManagement::upper($usedBy->get($u->usage_key)?->project),
                    'qty' => (float) $u->qty,
                ])->values()->all(),
            ];
        })->values();

        $hub = collect($d['action_hub']['rows'])->map(fn (array $r) => [
            'key' => $r['key'], 'label' => $r['label'],
            'red' => collect($r['red'])->map(fn ($a) => self::action($a))->values(),
            'orange' => collect($r['orange'])->map(fn ($a) => self::action($a))->values(),
            'red_count' => $r['red_count'], 'orange_count' => $r['orange_count'],
        ])->values();

        $lead = fn (array $l) => array_intersect_key($l, array_flip(['id', 'lead_no', 'customer', 'referred_by', 'assigned_to', 'status_label', 'message', 'follow_up']));

        return [
            'generated_at' => $d['generated_at'],
            'readiness' => [
                'red' => collect($d['readiness']['red'])->map($project)->values(),
                'orange' => collect($d['readiness']['orange'])->map($project)->values(),
                'red_count' => $d['readiness']['red_count'],
                'orange_count' => $d['readiness']['orange_count'],
            ],
            'action_hub' => ['rows' => $hub, 'red_count' => $d['action_hub']['red_count'], 'orange_count' => $d['action_hub']['orange_count']],
            'inventory' => [
                'rows' => $inventory,
                'zero_count' => $d['inventory']['red_count'],
                'shortage_count' => $d['inventory']['shortage_count'],
            ],
            'leads' => [
                'red' => collect($d['leads']['red'])->map($lead)->values(),
                'orange' => collect($d['leads']['orange'])->map($lead)->values(),
                'red_count' => $d['leads']['red_count'],
                'orange_count' => $d['leads']['orange_count'],
            ],
        ];
    }

    private static function action(array $a): array
    {
        return array_intersect_key($a, array_flip(['id', 'ticket_no', 'title', 'type', 'customer', 'project', 'due', 'assigned_to', 'status']));
    }
}
