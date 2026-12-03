<?php

/*
|--------------------------------------------------------------------------
| Action Hub (Workspace → Action Hub)
|--------------------------------------------------------------------------
|
| Appointments and follow-ups (snags, service visits, measurements…) with
| automatic status rules:
|   On Track  → Get Ready  from the first of the last `get_ready_working_days`
|               working days before the appointment's local date;
|   → Delayed  once the scheduled date AND time have passed while still pending.
| Completed and Abort are never changed automatically. A new date (Reschedule)
| recalculates the status. See App\Support\ActionHub.
|
| Working days: every day except `weekly_off` (Sunday) and the holidays in
| the admin-managed list (Action Hub → Working calendar, table
| action_hub_holidays). Saturday is a working day unless it is a holiday.
| No government holidays are assumed: add the official list for `location`.
*/

// Approved WhatsApp messages (COMMUNICATION.docx) — their wording lives only in whatsapp_messages.php.
$wa = require __DIR__.'/whatsapp_messages.php';

return [
    // Business location the holiday list applies to (shown with the calendar).
    // Prestige Ventures' registered address is Channapatna, Karnataka.
    'location' => env('ACTION_HUB_LOCATION', 'Channapatna, Karnataka, India'),

    // Every appointment date/time is entered, shown and compared in this zone.
    'timezone' => env('ACTION_HUB_TIMEZONE', 'Asia/Kolkata'),

    // Days of the week that are never working days (0 = Sunday … 6 = Saturday).
    'weekly_off' => [0],

    // "Get Ready" starts this many working days before the appointment date.
    'get_ready_working_days' => 2,

    // Dropdown options — spelling exactly as requested (2026-10-31).
    // These are the values stored in action_hub_actions.action_type and used by
    // validation and filters. Do not rename them, or existing records stop matching.
    // The five action types (Contact Lead and Measurements Scheduled were removed on 2026-11-10).
    'actions' => ['Snag', 'Service', 'Task', 'Installation', 'Other'],

    // Text shown for a stored value (page, filters, reports). The renames were
    // requested 2026-11-01. Actions not listed are shown as stored. A save that
    // sends a label instead of the value is accepted and stored as the value.
    'action_labels' => [
        'Installation' => 'Scheduled Installation',
    ],
    // "Assigned To": the seven names requested 2026-11-01 (spelling, capitals and order). Since
    // 2026-11-18 the list lives in the action_hub_assignees table (Action Hub → Team contacts: name +
    // contact number, admins can add people and update numbers); this list only seeded it and is the
    // fallback if that table is empty. Only listed names are accepted when an action is saved and offered
    // in the dropdowns and the filter. An action still saved with another name must be given one of
    // them on its next Submit.
    'assignees' => ['Ashu', 'Aamir', 'Arif', 'Faisal', 'FMW', 'Hadi', 'Akram'],

    // Snag and Service actions whose "Service Scheduled" / "Rescheduled" messages carry the assigned
    // person's name and contact number (templates.*.with_assignee). Stored action values.
    'assignee_contact_actions' => ['Snag', 'Service'],

    // Service tickets + WhatsApp messages (requested 2026-11-01). Only these stored action
    // values get a ticket, once, when the action is saved (App\Support\ActionHubWhatsapp).
    // Ticket: PREFIX-YYMM-NNN with ONE serial shared by all the prefixes per month
    // (Asia/Kolkata), e.g. PV-SG-2611-001, then PV-SV-2611-002, PV-INSTL-2611-003.
    // Sending uses the WhatsApp Cloud API settings in config/services.php
    // (WHATSAPP_TOKEN, WHATSAPP_PHONE_NUMBER_ID, WHATSAPP_SENDING_ENABLED).
    'whatsapp' => [
        'tickets' => [
            'Snag' => ['prefix' => 'PV-SG', 'service' => 'Snag'],
            'Service' => ['prefix' => 'PV-SV', 'service' => 'Service'],
            'Installation' => ['prefix' => 'PV-INSTL', 'service' => 'Installation'],
        ],

        // Action Hub phone numbers are 10-digit Indian mobiles; sent as 91XXXXXXXXXX.
        'country_code' => '91',

        // Feedback link in the "Service Completed & Handover Done" message only (given 2026-11-01).
        'feedback_link' => env('ACTION_HUB_FEEDBACK_URL', 'https://g.page/r/CSU2H9tOGNG0EBE/review'),

        // WhatsApp delivers a business-started message only as an APPROVED Meta TEMPLATE,
        // unless the customer wrote to the business number in the last 24 hours. So a message
        // can be sent only when its `meta` (env) names the approved template: its body must be
        // this text with the `params` as {{1}}, {{2}}, … in that order. Set
        // WHATSAPP_AH_ALLOW_SESSION_TEXT=true to also send messages WITHOUT an approved template
        // as plain text; WhatsApp then delivers them only inside that 24-hour window (its
        // refusal is shown on the page otherwise).
        'allow_session_text' => (bool) env('WHATSAPP_AH_ALLOW_SESSION_TEXT', false),

        // The messages, wording as requested 2026-11-01. The admin chooses one in Send WhatsApp;
        // nothing is sent automatically. Placeholders: {customer_name} {service_type} {ticket_no}
        // {date} {time} (current appointment, business time zone) {feedback_link} {message}.
        // The first nine are for ticket actions (Snag, Service, Scheduled Installation);
        // 'general' is for Task and Other (no ticket).
        'templates' => [
            'request_received' => [
                'label' => $wa['action_hub']['request_received']['label'],
                'text' => $wa['action_hub']['request_received']['text'],
                'params' => ['customer_name', 'service_type', 'ticket_no'],
                'meta' => env('WHATSAPP_AH_TEMPLATE_REQUEST_RECEIVED', env('WHATSAPP_ACTION_HUB_TEMPLATE')),
            ],
            'scheduled' => [
                'label' => $wa['action_hub']['scheduled']['label'],
                'text' => $wa['action_hub']['scheduled']['text'],
                'params' => ['customer_name', 'service_type', 'date', 'time', 'ticket_no'],
                'meta' => env('WHATSAPP_AH_TEMPLATE_SCHEDULED'),
                // Snag / Service: the same message with the assigned person's name and saved number.
                'with_assignee' => [
                    'text' => $wa['action_hub']['scheduled_with_assignee']['text'],
                    'params' => ['customer_name', 'service_name', 'date', 'time', 'ticket_no', 'assigned_person', 'assigned_phone'],
                    'meta' => env('WHATSAPP_AH_TEMPLATE_SCHEDULED_ASSIGNEE'),
                ],
            ],
            'approaching' => [
                'label' => $wa['action_hub']['approaching']['label'],
                'text' => $wa['action_hub']['approaching']['text'],
                'params' => ['customer_name', 'service_type', 'date', 'time', 'ticket_no'],
                'meta' => env('WHATSAPP_AH_TEMPLATE_APPROACHING'),
            ],
            'completed' => [
                'label' => $wa['action_hub']['completed']['label'],
                'text' => $wa['action_hub']['completed']['text'],
                'params' => ['customer_name', 'service_type', 'ticket_no', 'feedback_link'],
                'meta' => env('WHATSAPP_AH_TEMPLATE_COMPLETED'),
            ],
            'delayed_internal' => [
                'label' => $wa['action_hub']['delayed_internal']['label'],
                'text' => $wa['action_hub']['delayed_internal']['text'],
                'params' => ['customer_name', 'service_type', 'ticket_no'],
                'meta' => env('WHATSAPP_AH_TEMPLATE_DELAYED'),
            ],
            'rescheduled_customer' => [
                'label' => $wa['action_hub']['rescheduled_customer']['label'],
                'text' => $wa['action_hub']['rescheduled_customer']['text'],
                'params' => ['customer_name', 'service_type', 'date', 'time', 'ticket_no'],
                'meta' => env('WHATSAPP_AH_TEMPLATE_RESCHEDULED'),
                'with_assignee' => [
                    'text' => $wa['action_hub']['rescheduled_customer_with_assignee']['text'],
                    'params' => ['customer_name', 'service_name', 'date', 'time', 'ticket_no', 'assigned_person', 'assigned_phone'],
                    'meta' => env('WHATSAPP_AH_TEMPLATE_RESCHEDULED_ASSIGNEE'),
                ],
            ],
            'postponed_customer' => [
                'label' => $wa['action_hub']['postponed_customer']['label'],
                'text' => $wa['action_hub']['postponed_customer']['text'],
                'params' => ['customer_name', 'service_type', 'ticket_no'],
                'meta' => env('WHATSAPP_AH_TEMPLATE_POSTPONED'),
            ],
            'cancelled_customer' => [
                'label' => $wa['action_hub']['cancelled_customer']['label'],
                'text' => $wa['action_hub']['cancelled_customer']['text'],
                'params' => ['customer_name', 'service_type', 'ticket_no'],
                'meta' => env('WHATSAPP_AH_TEMPLATE_CANCELLED_CUSTOMER'),
            ],
            'cancelled_internal' => [
                'label' => $wa['action_hub']['cancelled_internal']['label'],
                'text' => $wa['action_hub']['cancelled_internal']['text'],
                'params' => ['customer_name', 'service_type', 'ticket_no'],
                'meta' => env('WHATSAPP_AH_TEMPLATE_CANCELLED_INTERNAL'),
            ],
            // Task and Other: a one-line message the admin types (shown in the
            // preview exactly as sent). No ticket.
            'general' => [
                'label' => 'General Message',
                'text' => "Dear {customer_name},\n\n{message}\n\nRegards,\nPrestige Ventures - Admin",
                'params' => ['customer_name', 'message'],
                'meta' => env('WHATSAPP_AH_TEMPLATE_GENERAL'),
            ],
        ],
        'template_language' => env('WHATSAPP_ACTION_HUB_TEMPLATE_LANG', 'en'),
    ],
    'statuses' => ['On Track', 'Get Ready', 'Delayed', 'Completed', 'Abort', 'Reschedule'],
];
