<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Leads workflow (config/leads.php): Lead IDs, the 14 statuses, lifecycle (active / closed /
 * archived), Red/Amber/Green from the stored dates, history and WhatsApp drafts.
 *
 * Everything here is server-side: the RAG colour and the Lead ID are never taken from a client.
 */
final class LeadWorkflow
{
    public const RECEIVED = 'LEAD-RCVD';

    public const NO_RESPONSE_CLOSE = 'ATT-3-CALL-LATER';

    public const ATTEMPTS = ['ATT-1-NP', 'ATT-1-CALL-LATER', 'ATT-2-NP', 'ATT-2-CALL-LATER', 'ATT-3-NP', 'ATT-3-CALL-LATER'];

    /** Statuses whose RAG follows the (re)scheduled measurement date; a date is required. */
    public const SCHEDULED = ['MSRMT-SCH', 'MSRMT-INC', 'MSRMT-DLY-RESCLD-ID', 'MSRMT-DLY-RESCLD-CD'];

    public const FULL = 'MSRMT-FULL';

    /** Quotation shared, waiting for the customer's response (2026-11-12): green, no timer. */
    public const QUOTE_SHARED = 'QUOTE-SHARED';

    public const ABORTS = ['MSRMT-ABRT-CL', 'MSRMT-ABRT-PV'];

    /** Final referral outcome set by the office (2026-11-09). Never marks a project completed. */
    public const WON = 'LEAD-WON';

    public const LOST = 'LEAD-LOST';

    /** Statuses that move a lead to the Archived tab: Won, Lost and the aborts ("Project Abort"). */
    public const ARCHIVING = [...self::ABORTS, self::WON, self::LOST];

    public const ACTIVE = 'active';

    public const CLOSED = 'closed';

    public const ARCHIVED = 'archived';

    public const GET_READY = 'Get ready';

    public const QUOTATION = 'Discuss quotation with Customer';

    /** List tabs on the Leads page (the archive is its own tab). */
    public const TABS = ['active', 'new', 'in_progress', 'measured', 'closed', 'archived'];

    /** @return array<string, string> code => label, in the required order */
    public static function statuses(): array
    {
        return (array) config('leads.statuses');
    }

    public static function label(?string $code): string
    {
        return self::statuses()[$code] ?? (string) $code;
    }

    public static function timezone(): string
    {
        return (string) config('leads.timezone', 'Asia/Kolkata');
    }

    /** @return string[] the Action Hub "Assigned To" names (same list, same rules). */
    public static function assignees(): array
    {
        return (array) config('action_hub.assignees', []);
    }

    private static function weeklyOff(): array
    {
        return array_map('intval', (array) config('leads.weekly_off', [0, 6]));
    }

    // ── Red / Amber / Green ─────────────────────────────────────────────

    /**
     * @return array{rag: 'red'|'amber'|'green'|'neutral', message: ?string}
     *
     * Dates are compared as calendar days in the business time zone, so the result does not depend
     * on the viewer's browser or time zone.
     */
    public static function rag(Lead $lead, ?CarbonInterface $now = null): array
    {
        $code = (string) $lead->status_code;
        $today = CarbonImmutable::instance($now ?? now())->setTimezone(self::timezone())->startOfDay();

        if ($lead->lifecycle === self::ARCHIVED || in_array($code, self::ARCHIVING, true)) {
            return ['rag' => 'neutral', 'message' => 'Archived'];
        }
        if ($code === self::NO_RESPONSE_CLOSE || $lead->lifecycle === self::CLOSED) {
            return ['rag' => 'red', 'message' => (string) config('leads.closed_no_response')];
        }
        if ($code === self::RECEIVED || in_array($code, self::ATTEMPTS, true)) {
            return ['rag' => 'red', 'message' => null];
        }
        if (in_array($code, self::SCHEDULED, true)) {
            if (! $lead->scheduled_at) {
                return ['rag' => 'red', 'message' => 'Measurement date missing'];
            }
            $day = CarbonImmutable::instance($lead->scheduled_at)->setTimezone(self::timezone())->startOfDay();
            if ($today->gt($day)) {
                return ['rag' => 'red', 'message' => 'Measurement overdue'];   // from the day after the scheduled date
            }
            $within = WorkingDays::countBetween($today, $day, self::weeklyOff());

            return $within <= (int) config('leads.get_ready_working_days', 2)
                ? ['rag' => 'amber', 'message' => self::GET_READY]                // includes the scheduled date itself
                : ['rag' => 'green', 'message' => null];
        }
        if ($code === self::QUOTE_SHARED) {
            return ['rag' => 'green', 'message' => null];
        }
        if ($code === self::FULL) {
            if (! $lead->measured_at) {
                return ['rag' => 'red', 'message' => self::QUOTATION];
            }
            $measured = CarbonImmutable::instance($lead->measured_at)->setTimezone(self::timezone())->startOfDay();
            $greenUntil = WorkingDays::add($measured, (int) config('leads.quotation_working_days', 2), self::weeklyOff());

            return $today->gt($greenUntil)
                ? ['rag' => 'red', 'message' => self::QUOTATION]
                : ['rag' => 'green', 'message' => null];
        }

        return ['rag' => 'red', 'message' => null];
    }

    /** Which list tab a lead belongs to (besides "active", which is every active lead). */
    public static function tab(Lead $lead): string
    {
        if ($lead->lifecycle !== self::ACTIVE) {
            return $lead->lifecycle;
        }

        return match (true) {
            $lead->status_code === self::RECEIVED => 'new',
            $lead->status_code === self::FULL => 'measured',
            default => 'in_progress',
        };
    }

    /** Coarse status kept in the legacy `status` column and shown to referral partners. */
    public static function legacyStatus(string $code): ?string
    {
        return match (true) {
            $code === self::RECEIVED => 'new',
            in_array($code, self::ATTEMPTS, true) => 'contacted',
            in_array($code, self::SCHEDULED, true) => 'scheduled',
            $code === self::FULL, $code === self::QUOTE_SHARED => 'completed', // partners see "Measured"
            default => null, // aborted: the legacy column keeps its last value
        };
    }

    public static function partnerStatus(Lead $lead): string
    {
        if ($lead->lifecycle !== self::ACTIVE) {
            return 'Closed';
        }

        return match (self::legacyStatus((string) $lead->status_code)) {
            'contacted' => 'Contacted',
            'scheduled' => 'Scheduled',
            'completed' => 'Measured',
            default => 'New',
        };
    }

    // ── Lead IDs ────────────────────────────────────────────────────────

    /**
     * Next PV-LD-YYMM-NNN for the month of $now (business time zone). Must run inside the transaction
     * that stores it: the counter row is written first, which takes the row lock (MySQL) / database
     * write lock (SQLite), so two requests can never read the same serial. Serials only go up, so an
     * ID is never reused, even after a lead is deleted. The unique index on leads.lead_no is the backstop.
     */
    public static function nextLeadNo(CarbonInterface $now): string
    {
        $period = CarbonImmutable::instance($now)->setTimezone(self::timezone())->format('ym');
        $table = DB::table('lead_id_counters');
        $table->clone()->insertOrIgnore(['period' => $period, 'last_serial' => 0, 'created_at' => now(), 'updated_at' => now()]);
        do {
            $table->clone()->where('period', $period)->increment('last_serial', 1, ['updated_at' => now()]);
            $no = sprintf('%s-%s-%03d', config('leads.id_prefix', 'PV-LD'), $period, (int) $table->clone()->where('period', $period)->value('last_serial'));
        } while (Lead::where('lead_no', $no)->exists());

        return $no;
    }

    // ── Create / update ─────────────────────────────────────────────────

    /**
     * New lead: always LEAD-RCVD (Red), active, with a server-generated Lead ID.
     *
     * @param array{client_name: string, client_phone: string, type: string, notes?: ?string,
     *              referral_partner_id?: ?int, assigned_to?: ?string, to_partner?: bool, to_customer?: bool} $in
     */
    public static function create(array $in, ?User $by, bool $demo = false, ?CarbonInterface $now = null): Lead
    {
        $now ??= now();

        return DB::transaction(function () use ($in, $by, $demo, $now) {
            $lead = new Lead([
                'referral_partner_id' => $in['referral_partner_id'] ?? null,
                'client_name' => trim((string) $in['client_name']),
                'project_name' => self::cleanProjectName($in['project_name'] ?? null),
                'client_phone' => (string) $in['client_phone'],
                'type' => (string) $in['type'],
                'notes' => self::cleanNotes($in['notes'] ?? null),
                'assigned_to' => $in['assigned_to'] ?? null,
                'to_partner' => (bool) ($in['to_partner'] ?? false),
                'to_customer' => (bool) ($in['to_customer'] ?? false),
            ]);
            $lead->status_code = self::RECEIVED;
            $lead->status = 'new';
            $lead->lifecycle = self::ACTIVE;
            $lead->lead_no = self::nextLeadNo($now);
            $lead->is_demo = $demo;
            $lead->version = 1; // the first edit must send this version
            $lead->created_by = $by?->id;
            $lead->updated_by = $by?->id;
            $lead->created_at = $now;
            $lead->updated_at = $now;
            // Commission (₹/SFT) for this referral: an explicit rate from the office, otherwise the partner's
            // offer that applies today; none when the partner has no offer. Stored on the lead, so later offers
            // never change it.
            $default = PartnerCommission::defaultFor($lead->referral_partner_id, $now);
            if (isset($in['commission_rate']) && $in['commission_rate'] !== '') {
                $lead->commission_rate = round((float) $in['commission_rate'], 2);
            } else {
                $lead->commission_rate = $default['commission_rate'];
                $lead->offer_assignment_id = $default['offer_assignment_id'];
            }
            if (isset($in['eligible_sft_override']) && $in['eligible_sft_override'] !== '') {
                $lead->eligible_sft_override = round((float) $in['eligible_sft_override'], 2);
            }
            $lead->save();

            self::log($lead, 'created', $by, ['new_status' => self::RECEIVED, 'new_assignee' => $lead->assigned_to,
                'details' => array_filter(['commission_rate' => $lead->commission_rate !== null ? (float) $lead->commission_rate : null,
                    'rate_from_offer' => $lead->offer_assignment_id ? true : null])], $now);
            if (! empty($in['order_code'])) {
                PartnerCommission::linkOrder($lead, (string) $in['order_code']);
                self::log($lead, 'project_linked', $by, ['details' => ['project' => (string) $in['order_code']]], $now);
            }

            return $lead;
        });
    }

    /**
     * Edit a lead (office). Version-checked: a stale edit is refused (409) instead of overwriting
     * someone else's change. Status rules: ATT-3-CALL-LATER closes the lead ("Closed Lead - No
     * response"); both aborts archive it; any other status on a closed/archived lead reopens it.
     * Nothing is ever deleted; every change is written to the history.
     *
     * @param array<string, mixed> $in validated fields (see Admin\LeadController::rules)
     * @throws LeadConflict
     */
    public static function update(Lead $lead, array $in, ?User $by, ?CarbonInterface $now = null): Lead
    {
        $now ??= now();

        return DB::transaction(function () use ($lead, $in, $by, $now) {
            /** @var Lead $l */
            $l = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            if (array_key_exists('version', $in) && (int) $in['version'] !== (int) $l->version) {
                throw new LeadConflict('This lead was changed by someone else since you opened it. Reload the lead and make your change again.');
            }

            $old = ['status' => $l->status_code, 'scheduled' => $l->scheduled_at, 'assignee' => $l->assigned_to, 'notes' => $l->notes, 'lifecycle' => $l->lifecycle];
            $changed = [];
            foreach (['client_name', 'client_phone', 'type', 'referral_partner_id', 'to_partner', 'to_customer'] as $f) {
                if (array_key_exists($f, $in)) {
                    $value = $f === 'client_name' ? trim((string) $in[$f]) : $in[$f];
                    if ($l->{$f} != $value) {
                        $changed[] = $f;
                    }
                    $l->{$f} = $value;
                }
            }
            if (array_key_exists('project_name', $in)) {
                $project = self::cleanProjectName($in['project_name']);
                if ($l->project_name !== $project) {
                    $changed[] = 'project_name';
                }
                $l->project_name = $project;
            }
            if (array_key_exists('assigned_to', $in)) {
                $l->assigned_to = $in['assigned_to'] ?: null;
            }
            if (array_key_exists('notes', $in)) {
                $l->notes = self::cleanNotes($in['notes']);
            }
            // Commission terms of this referral (office only). Status changes never touch them.
            $commission = [];
            foreach (['commission_rate', 'eligible_sft_override'] as $f) {
                if (array_key_exists($f, $in)) {
                    $new = $in[$f] === null || $in[$f] === '' ? null : round((float) $in[$f], 2);
                    $prev = $l->{$f} === null ? null : (float) $l->{$f};
                    if ($prev !== $new) {
                        $commission[$f] = [$prev, $new];
                        $l->{$f} = $new;
                        if ($f === 'commission_rate') {
                            $l->offer_assignment_id = null; // set by hand now, not from an offer
                        }
                    }
                }
            }
            $link = null;
            if (array_key_exists('order_code', $in)) {
                $current = \App\Models\OrderManagement\Order::where('lead_id', $l->id)->value('code');
                $wanted = $in['order_code'] !== null && trim((string) $in['order_code']) !== '' ? trim((string) $in['order_code']) : null;
                if ($current !== $wanted) {
                    $link = PartnerCommission::linkOrder($l, $wanted);
                }
            }

            $code = (string) ($in['status_code'] ?? $l->status_code);
            $l->status_code = $code;
            if ($legacy = self::legacyStatus($code)) {
                $l->status = $legacy;
            }
            if (in_array($code, self::SCHEDULED, true) && array_key_exists('scheduled_at', $in)) {
                $l->scheduled_at = self::parseLocal($in['scheduled_at']);
            }
            if ($code === self::FULL) {
                $l->measured_at = array_key_exists('measured_at', $in) && $in['measured_at']
                    ? self::parseLocal($in['measured_at'])
                    : ($l->measured_at ?? $now);
            }

            // Lifecycle from the status.
            $event = null;
            if ($code === self::NO_RESPONSE_CLOSE) {
                if ($l->lifecycle !== self::CLOSED) {
                    [$l->lifecycle, $l->closure_reason, $l->closed_at, $event] = [self::CLOSED, (string) config('leads.closed_no_response'), $now, 'closed'];
                }
            } elseif (in_array($code, self::ARCHIVING, true)) { // Won, Lost, Abort → Archived (history kept)
                if ($l->lifecycle !== self::ARCHIVED) {
                    [$l->lifecycle, $l->closure_reason, $l->closed_at, $event] = [self::ARCHIVED, self::label($code), $now, 'archived'];
                }
            } elseif ($l->lifecycle !== self::ACTIVE) {
                [$l->lifecycle, $l->closure_reason, $l->closed_at, $event] = [self::ACTIVE, null, null, 'reopened'];
            }

            $l->version = (int) $l->version + 1;
            $l->updated_by = $by?->id;
            $l->updated_at = $now;
            $l->save();

            if ($old['status'] !== $code) {
                self::log($l, 'status_changed', $by, ['old_status' => $old['status'], 'new_status' => $code], $now);
            }
            if ($event) {
                self::log($l, $event, $by, ['old_status' => $old['status'], 'new_status' => $code, 'details' => ['reason' => $l->closure_reason, 'from' => $old['lifecycle']]], $now);
            }
            if (! self::sameMoment($old['scheduled'], $l->scheduled_at)) {
                self::log($l, $old['scheduled'] ? 'rescheduled' : 'scheduled', $by, [
                    'old_scheduled_at' => $old['scheduled'], 'new_scheduled_at' => $l->scheduled_at, 'new_status' => $code,
                ], $now);
            }
            if ($old['assignee'] !== $l->assigned_to) {
                self::log($l, 'assigned', $by, ['old_assignee' => $old['assignee'], 'new_assignee' => $l->assigned_to], $now);
            }
            if ((string) $old['notes'] !== (string) $l->notes) {
                self::log($l, 'note_edited', $by, ['old_notes' => $old['notes']], $now);  // the earlier text is kept here
            }
            if ($changed) {
                self::log($l, 'edited', $by, ['details' => ['fields' => $changed]], $now);
            }
            if ($commission) {
                self::log($l, 'commission_updated', $by, ['details' => $commission], $now);
            }
            if ($link) {
                self::log($l, $link[1] ? 'project_linked' : 'project_unlinked', $by, ['details' => ['from' => $link[0], 'project' => $link[1]]], $now);
            }

            return $l;
        });
    }

    private static function cleanNotes(mixed $notes): ?string
    {
        $text = trim(str_replace("\r\n", "\n", (string) $notes));

        return $text === '' ? null : $text;
    }

    private static function sameMoment(?CarbonInterface $a, ?CarbonInterface $b): bool
    {
        return ($a === null && $b === null) || ($a !== null && $b !== null && $a->equalTo($b));
    }

    /** "2026-11-05T10:30" entered in the business time zone → UTC moment. */
    public static function parseLocal(?string $value): ?CarbonImmutable
    {
        return $value ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $value, self::timezone())->utc() : null;
    }

    public static function local(?CarbonInterface $t, string $format = 'Y-m-d\TH:i'): ?string
    {
        return $t ? CarbonImmutable::instance($t)->setTimezone(self::timezone())->format($format) : null;
    }

    public static function log(Lead $lead, string $event, ?User $by, array $data = [], ?CarbonInterface $now = null): LeadEvent
    {
        return LeadEvent::create($data + [
            'lead_id' => $lead->id,
            'event' => $event,
            'user_id' => $by?->id,
            'user_name' => $by?->name,
            'created_at' => $now ?? now(),
        ]);
    }

    // ── Lists and output ────────────────────────────────────────────────

    public static function query(string $tab, ?string $search = null): Builder
    {
        $q = Lead::query()->with(['partner:id,name,phone,company', 'measurement:id,lead_id,status', 'order.receipts'])
            ->withSum(['commissionPayments as commission_received' => fn ($p) => $p->where('status', \App\Models\PartnerCommissionPayment::PAID)], 'amount');
        match ($tab) {
            'closed' => $q->where('lifecycle', self::CLOSED),
            'archived' => $q->where('lifecycle', self::ARCHIVED),
            'new' => $q->where('lifecycle', self::ACTIVE)->where('status_code', self::RECEIVED),
            'measured' => $q->where('lifecycle', self::ACTIVE)->where('status_code', self::FULL),
            'in_progress' => $q->where('lifecycle', self::ACTIVE)->whereNotIn('status_code', [self::RECEIVED, self::FULL]),
            default => $q->where('lifecycle', self::ACTIVE),
        };
        if ($search !== null && trim($search) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($search)).'%';
            $q->where(fn (Builder $w) => $w->where('client_name', 'like', $like)->orWhere('client_phone', 'like', $like)->orWhere('lead_no', 'like', $like));
        }

        return $q;
    }

    /** @return array<string, int> counts per tab, from the stored records */
    public static function counts(): array
    {
        $rows = Lead::query()->selectRaw('lifecycle, status_code, count(*) as n')->groupBy('lifecycle', 'status_code')->get();
        $out = array_fill_keys(self::TABS, 0);
        foreach ($rows as $r) {
            $n = (int) $r->n;
            if ($r->lifecycle === self::ACTIVE) {
                $out['active'] += $n;
                $out[$r->status_code === self::RECEIVED ? 'new' : ($r->status_code === self::FULL ? 'measured' : 'in_progress')] += $n;
            } elseif (isset($out[$r->lifecycle])) {
                $out[$r->lifecycle] += $n;
            }
        }

        return $out;
    }

    public static function present(Lead $l, ?CarbonInterface $now = null): array
    {
        return [
            'id' => $l->id,
            'lead_no' => $l->lead_no,
            'client_name' => $l->client_name,
            'project_name' => $l->project_name,
            'client_phone' => $l->client_phone,
            'type' => $l->type,
            'notes' => $l->notes,
            'status' => $l->status,
            'status_code' => $l->status_code,
            'status_label' => self::label($l->status_code),
            'rag' => self::rag($l, $now),
            'tab' => self::tab($l),
            'assigned_to' => $l->assigned_to,
            'scheduled_at' => self::local($l->scheduled_at),
            'measured_at' => self::local($l->measured_at),
            'lifecycle' => $l->lifecycle,
            'closure_reason' => $l->closure_reason,
            'closed_at' => $l->closed_at?->toIso8601String(),
            'to_partner' => (bool) $l->to_partner,
            'to_customer' => (bool) $l->to_customer,
            'version' => (int) $l->version,
            'is_demo' => (bool) $l->is_demo,
            'referral_partner_id' => $l->referral_partner_id,
            'partner' => $l->partner ? ['id' => $l->partner->id, 'name' => $l->partner->name, 'phone' => $l->partner->phone, 'company' => $l->partner->company] : null,
            'measurement_id' => $l->measurement?->id,
            'measurement_status' => $l->measurement?->status,
            'created_at' => $l->created_at?->toIso8601String(),
            'updated_at' => $l->updated_at?->toIso8601String(),
            'offer_assignment_id' => $l->offer_assignment_id,
            'commission' => PartnerCommission::summary($l),
        ];
    }

    public static function presentEvent(LeadEvent $e): array
    {
        return [
            'id' => $e->id,
            'event' => $e->event,
            'user' => $e->user_name,
            'at' => $e->created_at?->toIso8601String(),
            'old_status' => $e->old_status ? self::label($e->old_status) : null,
            'new_status' => $e->new_status ? self::label($e->new_status) : null,
            'old_scheduled_at' => self::local($e->old_scheduled_at),
            'new_scheduled_at' => self::local($e->new_scheduled_at),
            'old_assignee' => $e->old_assignee,
            'new_assignee' => $e->new_assignee,
            'old_notes' => $e->old_notes,
            'details' => $e->details,
        ];
    }

    // ── WhatsApp drafts ─────────────────────────────────────────────────

    /** Lead status → approved customer message (config/whatsapp_messages.php, Fenestro_Lead_Messages.pdf of 2026-12-03). */
    public const CUSTOMER_MESSAGES = [
        self::RECEIVED => ['lead', 'enquiry_received'],
        'ATT-1-NP' => ['lead', 'attempt_1_not_reachable'], 'ATT-1-CALL-LATER' => ['lead', 'attempt_1_call_back'],
        'ATT-2-NP' => ['lead', 'attempt_2_not_reachable'], 'ATT-2-CALL-LATER' => ['lead', 'attempt_2_call_back'],
        'ATT-3-NP' => ['lead', 'attempt_3_not_reachable'], 'ATT-3-CALL-LATER' => ['lead', 'attempt_3_call_back'],
        'MSRMT-SCH' => ['lead', 'measurement_scheduled'],
        'MSRMT-INC' => ['lead', 'measurement_incomplete'],
        'MSRMT-DLY-RESCLD-ID' => ['lead', 'measurement_rescheduled_internal'],
        'MSRMT-DLY-RESCLD-CD' => ['lead', 'measurement_rescheduled_customer'],
        self::FULL => ['lead', 'measurement_completed'],
        'QUOTE-SHARED' => ['lead', 'quotation_shared'],             // the Leads version (Customer & Orders keeps its own)
        'MSRMT-ABRT-PV' => ['lead', 'closed_internal'],
        'MSRMT-ABRT-CL' => ['lead', 'closed_customer'],
        'LEAD-WON' => ['lead', 'lead_won'],
        'LEAD-LOST' => ['lead', 'closed_customer'],                  // closed at the customer's side / unable to reach
    ];

    /**
     * Lead status → message for the referring partner: the partner version of the customer message for the same
     * status (Fenestro_Lead_Messages.pdf of 2026-12-03, addressed to {partner_name}).
     */
    public const PARTNER_MESSAGES = [
        self::RECEIVED => ['lead_partner', 'referral_received'],
        'ATT-1-NP' => ['lead_partner', 'attempt_1_not_reachable'], 'ATT-1-CALL-LATER' => ['lead_partner', 'attempt_1_call_back'],
        'ATT-2-NP' => ['lead_partner', 'attempt_2_not_reachable'], 'ATT-2-CALL-LATER' => ['lead_partner', 'attempt_2_call_back'],
        'ATT-3-NP' => ['lead_partner', 'attempt_3_not_reachable'], 'ATT-3-CALL-LATER' => ['lead_partner', 'attempt_3_call_back'],
        'MSRMT-SCH' => ['lead_partner', 'measurement_scheduled'],
        'MSRMT-INC' => ['lead_partner', 'measurement_incomplete'],
        'MSRMT-DLY-RESCLD-ID' => ['lead_partner', 'measurement_rescheduled_internal'],
        'MSRMT-DLY-RESCLD-CD' => ['lead_partner', 'measurement_rescheduled_customer'],
        self::FULL => ['lead_partner', 'measurement_completed'],
        'QUOTE-SHARED' => ['lead_partner', 'quotation_shared'],
        'MSRMT-ABRT-PV' => ['lead_partner', 'closed_internal'],
        'MSRMT-ABRT-CL' => ['lead_partner', 'closed_customer'],
        'LEAD-WON' => ['lead_partner', 'lead_won'],
        'LEAD-LOST' => ['lead_partner', 'closed_customer'],             // as for the customer: closed / unable to reach
    ];

    /** What to tell the admin when a placeholder has no value on the lead. */
    private const MISSING = [
        'customer_name' => 'the customer name',
        'project_name' => 'the project name (Edit lead → Project name)',
        'partner_name' => 'the referring partner’s name',
        'date' => 'the measurement date and time',
        'time' => 'the measurement date and time',
        'callback_date' => 'the call-back date (enter it in the WhatsApp dialog)',
    ];

    /** Call Back Requested statuses: their messages' {date} is the call-back date entered in the WhatsApp dialog. */
    public const CALL_BACK_STATUSES = ['ATT-1-CALL-LATER', 'ATT-2-CALL-LATER', 'ATT-3-CALL-LATER'];

    /**
     * Messages for the chosen recipients (click-to-chat drafts, the same workflow as Action Hub and
     * Receivables: the admin opens the chat and presses Send in WhatsApp — nothing is sent from the
     * server, so nothing is ever reported as sent). Texts are the approved messages for the lead's
     * status; a draft is never prepared while one of its placeholders has no value.
     *
     * @return array{recipients: list<array{kind: string, name: string, phone: string, wa_number: ?string, text: string, label: string}>, problem: ?string}
     */
    public static function whatsappDrafts(Lead $l, bool $toPartner, bool $toCustomer, ?CarbonInterface $now = null, ?string $callbackDate = null): array
    {
        if (! $toPartner && ! $toCustomer) {
            return ['recipients' => [], 'problem' => 'Select at least one recipient'];
        }
        if ($toPartner && (! $l->partner || ! preg_match('/^\d{10}$/', (string) $l->partner->phone))) {
            return ['recipients' => [], 'problem' => 'This lead has no referring partner with a WhatsApp number. Untick "To Partner" or set Referred By.'];
        }
        if ($toCustomer && ! preg_match('/^\d{10}$/', (string) $l->client_phone)) {
            return ['recipients' => [], 'problem' => 'The customer phone number is missing or not a 10-digit mobile number.'];
        }

        $values = [
            'customer_name' => trim((string) $l->client_name),
            'project_name' => trim((string) $l->project_name),
            'partner_name' => trim((string) $l->partner?->name),
            // {date}/{time}: the measurement appointment (only the scheduled-measurement messages use them).
            'date' => $l->scheduled_at ? self::local($l->scheduled_at, 'd M Y') : null,
            'time' => $l->scheduled_at ? self::local($l->scheduled_at, 'h:i A') : null,
        ];
        $callBack = in_array($l->status_code, self::CALL_BACK_STATUSES, true);
        if ($callBack) {
            // Call Back Requested: {date} is the call-back date the admin entered for this draft (never a measurement date).
            $values['date'] = $callbackDate ? CarbonImmutable::createFromFormat('!Y-m-d', $callbackDate, self::timezone())->format('d M Y') : null;
        }
        $out = [];
        foreach (array_filter([$toCustomer ? 'customer' : null, $toPartner ? 'partner' : null]) as $kind) {
            [$cat, $key] = ($kind === 'customer' ? self::CUSTOMER_MESSAGES : self::PARTNER_MESSAGES)[$l->status_code] ?? [null, null];
            if (! $key) {
                return ['recipients' => [], 'problem' => 'There is no approved WhatsApp message for the status “'.self::label($l->status_code).'”.'];
            }
            $filled = WhatsappMessages::fill(WhatsappMessages::text($cat, $key), $values);
            if ($filled['text'] === null) {
                $need = array_values(array_unique(array_map(fn ($f) => self::MISSING[$callBack && $f === 'date' ? 'callback_date' : $f] ?? $f, $filled['missing'])));

                return ['recipients' => [], 'problem' => 'The “'.WhatsappMessages::label($cat, $key).'” message needs '.implode(' and ', $need).'. '
                    .($callBack && in_array('date', $filled['missing'], true) ? 'Nothing was prepared.' : 'Add it to the lead first — nothing was prepared.')];
            }
            $out[] = $kind === 'customer'
                ? self::recipient($l, 'customer', $l->client_name, $l->client_phone, $filled['text'], WhatsappMessages::label($cat, $key))
                : self::recipient($l, 'partner', $l->partner->name, $l->partner->phone, $filled['text'], WhatsappMessages::label($cat, $key));
        }

        return ['recipients' => $out, 'problem' => null];
    }

    private static function recipient(Lead $l, string $kind, string $name, string $phone, string $text, string $label): array
    {
        return [
            'kind' => $kind,
            'name' => $name,
            'phone' => $phone,
            // Demo records: the chat opens WITHOUT a recipient, so a fictional number is never messaged.
            'wa_number' => $l->is_demo ? null : config('action_hub.whatsapp.country_code', '91').$phone,
            'text' => $text,
            'label' => $label,
        ];
    }

    /** Project name as stored: trimmed, single spaces, null when empty. */
    public static function cleanProjectName(?string $value): ?string
    {
        $v = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return $v === '' ? null : mb_substr($v, 0, 255);
    }

    /** Recorded when drafts are prepared (who, which recipient kinds) — never numbers or message text. */
    public static function logWhatsapp(Lead $l, array $kinds, ?User $by): void
    {
        self::log($l, 'whatsapp_draft', $by, ['new_status' => $l->status_code, 'details' => ['recipients' => $kinds, 'mode' => 'draft']]);
    }
}
