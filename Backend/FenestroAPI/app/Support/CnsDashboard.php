<?php

namespace App\Support;

use App\Models\ActionHub\Action;
use App\Models\Lead;
use App\Models\OrderManagement\InventoryProfile;
use App\Models\OrderManagement\Order;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * CNS Dashboard (2026-11-09; Opportunity Progress Monitor added 2026-11-10): red and orange counts from five modules, read-only. Every rule is the source
 * module's own — nothing is recalculated differently here — so each count equals what that module shows:
 *
 *  - Production Readiness & Control (active projects = PROJ STATUS COMM not a completion value):
 *      red    = PROJ STATUS COMM is red (nothing shared yet, or its 4-day green period has passed — Order::isCommFresh);
 *      orange = PROJ STATUS COMM is green, but at least one other readiness status is still pending (red cell).
 *    Each project is in at most one list.
 *  - Receivables (Order::isCollectible — money due and not archived; written-off projects never count): red = completed projects, orange = active ones.
 *  - Action Hub (statuses after ActionHub::refresh(), as the Action Hub page shows them): red = Delayed,
 *    orange = Get Ready; one row per action type (the five in config action_hub.actions).
 *  - Inventory: red = current stock ≤ 0 (InventoryProfile::currentStock); shortage = InventoryProfile::isShort
 *    (stock ≤ 0 and still needed by a project — the same profiles are also in red, as in Inventory's own summary).
 *  - Opportunity Progress Monitor (Fenestro Leads; active leads = the Leads page's "Active" tab, LeadWorkflow::query):
 *      red = LeadWorkflow::rag() 'red', orange = LeadWorkflow::rag() 'amber' (the Leads page's Red / Amber).
 *    Closed (no response) and archived leads are not active, so they are not monitored. Each lead is in one list.
 */
class CnsDashboard
{
    /** Values the CNS board shows as done (green) besides the configured 'done' lists (dashboard.html statusDone). */
    private const FIXED_DONE = ['YES', 'AVAILABLE', 'PACKED', 'SHARED', 'INFORMED', 'PROJECT COMPLETED', 'NOT APPLICABLE'];

    /** Action Hub rows in display order: stored action value => heading. */
    private const ACTION_ROWS = [
        'Snag' => 'Snags',
        'Service' => 'Services',
        'Task' => 'Tasks',
        'Installation' => 'Scheduled Installation',
        'Other' => 'Others',
    ];

    public static function build(): array
    {
        $orders = Order::with('receipts')->orderByDesc('id')->get();

        return [
            'generated_at' => now()->toIso8601String(),
            'readiness' => self::readiness($orders),
            'receivables' => self::receivables($orders),
            'action_hub' => self::actionHub(),
            'inventory' => self::inventory(),
            'leads' => self::leads(),
        ];
    }

    // ── A. Production Readiness & Control ───────────────────────────────────────

    /** Status values the CNS board shows as done (green): the fixed ones plus every column's configured 'done' list. */
    public static function doneValues(): array
    {
        $done = array_fill_keys(self::FIXED_DONE, true);
        foreach (OrderManagement::statuses() as $s) {
            foreach ($s['done'] ?? [] as $v) {
                $done[$v] = true;
            }
        }

        return $done;
    }

    private static function readiness(Collection $orders): array
    {
        $statuses = OrderManagement::statuses();
        $commKey = config('cns.comm_colour.status', 'comm');
        $done = self::doneValues();
        $names = User::whereIn('id', $orders->pluck('updated_by')->filter()->unique())->pluck('name', 'id');

        $red = $orange = [];
        foreach ($orders as $o) {
            if ($o->isCompleted()) {
                continue; // PROJECT COMPLETED / PROJECT ABORT: not an active project
            }
            $values = OrderManagement::normaliseStatuses($o->statuses ?? []);
            $pending = [];
            foreach ($statuses as $key => $s) {
                if ($key !== $commKey && ! isset($done[$values[$key] ?? $s['default']])) {
                    $pending[] = ['label' => $s['label'], 'value' => self::shown($s, $values[$key] ?? $s['default'])];
                }
            }
            $fresh = $o->isCommFresh();
            if ($fresh && ! $pending) {
                continue; // green: nothing to act on
            }
            $comm = $values[$commKey] ?? null;
            $until = $o->commFreshUntil();
            $row = [
                'id' => $o->code,
                'project' => $o->project,
                'customer' => $o->customer,
                'confirmed' => $o->confirmed?->toDateString(),
                'installation_date' => $o->installation_date?->toDateString(),
                'comm_status' => self::shown($statuses[$commKey] ?? [], $comm),
                'comm_reason' => $fresh
                    ? 'Communication up to date until '.$until->timezone(LeadWorkflow::timezone())->format('d M Y, h:i A')
                    : ($until ? 'Red since '.$until->timezone(LeadWorkflow::timezone())->format('d M Y, h:i A').' (4 days passed)' : 'Not shared yet'),
                'pending' => $pending,
                'pending_count' => count($pending),
                'updated_by' => $names[$o->updated_by] ?? null,
            ];
            if ($fresh) {
                $orange[] = $row;
            } else {
                $red[] = $row;
            }
        }

        return ['red' => $red, 'orange' => $orange, 'red_count' => count($red), 'orange_count' => count($orange)];
    }

    /** A value as the CNS board shows it (legacy NO / YET TO START → "YET TO SHARE"). */
    public static function shown(array $status, ?string $value): ?string
    {
        return $status['legacy_labels'][$value] ?? $value;
    }

    // ── B. Receivables ──────────────────────────────────────────────────────────

    private static function receivables(Collection $orders): array
    {
        $rows = $orders->filter(fn (Order $o) => $o->isCollectible())->map(fn (Order $o) => $o->receivableSummary());
        $bucket = fn (Collection $c) => ['count' => $c->count(), 'outstanding' => round($c->sum('outstanding'), 2)];

        return [
            'red' => $bucket($rows->where('completed', true)),
            'orange' => $bucket($rows->where('completed', false)),
            'total' => $rows->count(),
        ];
    }

    // ── C. Action Hub ───────────────────────────────────────────────────────────

    private static function actionHub(): array
    {
        ActionHub::refresh(); // due automatic changes first — exactly what opening Action Hub does
        $actions = Action::whereIn('status', [ActionHub::DELAYED, ActionHub::GET_READY])->orderBy('scheduled_at')->orderBy('id')->get();

        $known = array_keys(self::ACTION_ROWS);
        $rows = [];
        foreach (self::ACTION_ROWS as $type => $label) {
            // Any stored value not in the list (never expected) is shown under Others, so nothing is missed.
            $mine = $actions->filter(fn (Action $a) => $type === 'Other' ? ! in_array($a->action_type, array_diff($known, ['Other']), true) : $a->action_type === $type);
            $present = fn (Action $a) => [
                'id' => $a->id,
                'ticket_no' => $a->ticket_no,
                'title' => $a->description,
                'type' => $a->action_type === 'Other' && $a->action_other ? 'Other: '.$a->action_other : ActionHub::actionLabel($a->action_type),
                'customer' => OrderManagement::upper($a->customer),
                'project' => OrderManagement::upper($a->project),
                'due' => ActionHub::local($a->scheduled_at),
                'assigned_to' => $a->assigned_to,
                'status' => $a->status,
            ];
            $red = $mine->where('status', ActionHub::DELAYED)->map($present)->values();
            $orange = $mine->where('status', ActionHub::GET_READY)->map($present)->values();
            $rows[] = ['key' => $type, 'label' => $label, 'red' => $red, 'orange' => $orange, 'red_count' => $red->count(), 'orange_count' => $orange->count()];
        }

        return [
            'rows' => $rows,
            'red_count' => $actions->where('status', ActionHub::DELAYED)->count(),
            'orange_count' => $actions->where('status', ActionHub::GET_READY)->count(),
        ];
    }

    // ── D. Inventory ────────────────────────────────────────────────────────────

    private static function inventory(): array
    {
        $profiles = InventoryProfile::with('usages')->orderBy('code')->get();
        $present = fn (InventoryProfile $p) => [
            'code' => $p->code,
            'item' => $p->item,
            'unit' => $p->unit,
            'current_stock' => $p->currentStock(),
            'projects' => $p->usages->filter(fn ($u) => (float) $u->qty > 0)->count(),
            'shortage' => $p->isShort(),
        ];
        $red = $profiles->filter(fn (InventoryProfile $p) => $p->currentStock() <= 0)->map($present)->values();
        $short = $profiles->filter(fn (InventoryProfile $p) => $p->isShort())->map($present)->values();

        return ['red' => $red, 'shortage' => $short, 'red_count' => $red->count(), 'shortage_count' => $short->count(), 'profiles' => $profiles->count()];
    }

    // ── E. Opportunity Progress Monitor (Fenestro Leads) ──────────────────────────────

    /**
     * The same lead records and the same classification as Fenestro Leads: the "Active" tab's query
     * (LeadWorkflow::query) and its Red / Amber / Green rule (LeadWorkflow::rag). Nothing is copied or
     * stored, so every change made in Fenestro Leads shows here on the next refresh. Each lead is counted
     * once (it has one colour). Phone numbers are not sent.
     */
    private static function leads(): array
    {
        $now = now();
        $rows = LeadWorkflow::query(LeadWorkflow::ACTIVE)->orderByDesc('id')->get()->map(function (Lead $l) use ($now) {
            $rag = LeadWorkflow::rag($l, $now);
            $followUp = match (true) {
                $l->status_code === LeadWorkflow::FULL && $l->measured_at !== null => ['kind' => 'Measured', 'at' => LeadWorkflow::local($l->measured_at)],
                in_array($l->status_code, LeadWorkflow::SCHEDULED, true) && $l->scheduled_at !== null => ['kind' => 'Scheduled', 'at' => LeadWorkflow::local($l->scheduled_at)],
                default => ['kind' => 'Last update', 'at' => LeadWorkflow::local($l->updated_at)],
            };

            return [
                'id' => $l->id,
                'lead_no' => $l->lead_no,
                'customer' => $l->client_name,
                'referred_by' => $l->partner?->name,
                'assigned_to' => $l->assigned_to,
                'status_code' => $l->status_code,
                'status_label' => LeadWorkflow::label($l->status_code),
                'rag' => $rag['rag'],
                'message' => $rag['message'],
                'follow_up' => $followUp,
            ];
        });
        // Longest-waiting first: earliest follow-up date/time on top.
        $list = fn (string $rag) => $rows->where('rag', $rag)->sortBy(fn (array $r) => $r['follow_up']['at'] ?? '')->values();
        $red = $list('red');
        $orange = $list('amber');

        return [
            'red' => $red, 'orange' => $orange,
            'red_count' => $red->count(), 'orange_count' => $orange->count(),
            'green_count' => $rows->where('rag', 'green')->count(),
            'total' => $rows->count(),
        ];
    }
}
