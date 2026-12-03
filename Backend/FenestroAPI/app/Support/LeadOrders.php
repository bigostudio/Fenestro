<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\OrderManagement\Order;

/**
 * Fenestro Leads → Customer & Order Record (approved 2026-12-02).
 *
 * Every lead whose status is LEAD-WON is offered in Customer & Order Record. A lead is one customer project
 * (client name, phone, project name), so a customer with several projects is several won leads; the lead's
 * id is the project's stable id. A project is "awaiting an order" until a Customer & Orders project is linked
 * to its lead (om_orders.lead_id, unique), either by a Lead Order or by linking in Fenestro Leads.
 *
 * Customers are grouped by name + phone (approved): two JOHN leads with different phone numbers are two
 * customers.
 */
final class LeadOrders
{
    /** Won leads, newest first, with the Customer & Orders project linked to each (null = awaiting an order). */
    public static function wonLeads(): array
    {
        $leads = Lead::query()
            ->where('status_code', LeadWorkflow::WON)
            ->orderByDesc('id')
            ->limit(5000)
            ->get(['id', 'lead_no', 'client_name', 'client_phone', 'project_name', 'type', 'closed_at', 'updated_at']);
        $orders = Order::whereIn('lead_id', $leads->pluck('id'))->pluck('code', 'lead_id');

        return $leads->map(fn (Lead $l) => [
            'leadId'      => $l->id,
            'leadNo'      => $l->lead_no,
            'customer'    => OrderManagement::upper($l->client_name),
            'phone'       => (string) $l->client_phone,
            'project'     => OrderManagement::upper($l->project_name),
            'type'        => $l->type,
            'customerKey' => self::customerKey($l->client_name, $l->client_phone),
            'wonAt'       => OrderManagement::iso($l->closed_at ?? $l->updated_at),
            // Customer & Orders project created from (or linked to) this lead; null while awaiting an order.
            'orderId'     => $orders[$l->id] ?? null,
        ])->values()->all();
    }

    /** Same customer = same name (case and spacing ignored) and same phone number (digits only, last 10). */
    public static function customerKey(?string $name, ?string $phone): string
    {
        $n = preg_replace('/\s+/u', ' ', mb_strtoupper(trim((string) $name)));
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return $n.'|'.substr($digits, -10);
    }
}
