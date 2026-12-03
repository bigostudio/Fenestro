<?php

/*
|--------------------------------------------------------------------------
| CNS Dashboard configuration (Order Management → CNS Dashboard)
|--------------------------------------------------------------------------
|
| Single place to change status columns, their dropdown options and the
| WhatsApp draft texts. The backend validates against this file and the
| dashboard builds its columns from it (sent with /admin/order-management/data).
|
| - Order of 'statuses' = column order on the CNS Dashboard and order form.
| - 'default' must be one of 'options'.
| - 'done' values show green (no further action); everything else shows red.
| - 'replace' (optional): selecting the key saves the value instead (e.g. PROFILE AVAILABLE:
|   AWAITING DELIVERY → ORDER GASKET FOR COLOR PROFILE).
| - Removing an option that is already saved on an order makes that order fall
|   back to 'default' when displayed, so change options with care.
*/

// Approved WhatsApp messages (COMMUNICATION.docx) — their wording lives only in whatsapp_messages.php.
$wa = require __DIR__.'/whatsapp_messages.php';

return [

    'statuses' => [
        // ── The 8 statuses from the CNS workbook (MyFile.xlsx, CNS DASHBOARD V1.0/V2.0) ──
        // Options/defaults match the workbook's dropdown lists. Exception: the
        // workbook's EXCEPTIONS INFORMED list is "NOT APPLICABLE, INFORMED" with
        // a default of YET TO SHARE; YET TO SHARE stays selectable as in the
        // approved prototype.
        // PROJ STATUS COMM (requested 2026-10-21): the 12 requested options.
        // YET TO SHARE is the default for every new project and always red
        // (YET TO START was removed from the list); any other
        // selected status is green for 4 days from the moment it was selected
        // (comm_colour below), then red — the value itself never changes.
        // PROJECT COMPLETED completes the project (archived once fully paid).
        // PROJECT ABORT closes the project and archives it straight away,
        // whatever is still due (comm_reset.archive_values below).
        // 'legacy' values are still accepted and kept on orders that already
        // have them (never offered for new choices). Legacy NO and YET TO
        // START are shown as "YET TO SHARE" (all mean "not shared yet"; see
        // legacy_labels) — the stored value is kept until a status is chosen.
        'comm' => [
            'label'   => 'PROJ STATUS COMM',
            // INST SCHD / INST POSTPONED / INST RESCHD (2026-11-14): installation scheduled, postponed at
            // the customer's request, rescheduled at the customer's request — each opens its approved message.
            // PRODUCTION COMPLETED (2026-11-18): production finished; opens the Production Completed message.
            // It only reports progress: it does not complete or archive the project (PROJECT COMPLETED does).
            'options' => [
                'QSHARE', 'ADV RCVD', 'PART PAY RCVD', 'FULL PAY RCVD', 'MATRL ARIVD',
                'PROD STRTD', 'PRODUCTION COMPLETED', 'INST SCHD', 'INST STRTD', 'HAND OVER', 'FEEDBACK REQ', 'INSTAL DELAY',
                'INST POSTPONED', 'INST RESCHD',
                'YET TO SHARE', 'PROJECT COMPLETED', 'PROJECT ABORT',
            ],
            'legacy'        => ['NO', 'YES', 'YET TO START'],
            'legacy_labels' => ['NO' => 'YET TO SHARE', 'YET TO START' => 'YET TO SHARE'],
            'default'       => 'YET TO SHARE',
            'done'    => [
                'YES', 'PROJECT COMPLETED', 'PROJECT ABORT',
                'QSHARE', 'ADV RCVD', 'PART PAY RCVD', 'FULL PAY RCVD', 'MATRL ARIVD',
                'PROD STRTD', 'PRODUCTION COMPLETED', 'INST SCHD', 'INST STRTD', 'HAND OVER', 'FEEDBACK REQ', 'INSTAL DELAY',
                'INST POSTPONED', 'INST RESCHD',
            ],
        ],
        'profile' => [
            'label'   => 'PROFILE AVAILABLE',
            'options' => ['YET TO ORDER', 'AWAITING DELIVERY', 'AVAILABLE'],
            // Approved 2026-12-02: choosing AWAITING DELIVERY in this column saves ORDER GASKET FOR COLOR
            // PROFILE (the next action), which the column then shows. Applied by the server on every save
            // (OrderManagement::normaliseStatuses), so the order form, the board and the cards all agree.
            // It is a pending (red) status, like AWAITING DELIVERY. Only this column; GLASS AVAILABLE etc. unchanged.
            'replace' => ['AWAITING DELIVERY' => 'ORDER GASKET FOR COLOR PROFILE'],
            'default' => 'YET TO ORDER',
            'done'    => ['AVAILABLE'],
        ],
        'sizeqc' => [
            'label'   => 'SIZE & DESIGN QC',
            'options' => ['YES', 'NO'],
            'default' => 'NO',
            'done'    => ['YES'],
        ],
        'glass' => [
            'label'   => 'GLASS AVAILABLE',
            'options' => ['YET TO ORDER', 'AWAITING DELIVERY', 'AVAILABLE'],
            'default' => 'YET TO ORDER',
            'done'    => ['AVAILABLE'],
        ],
        'prodHardware' => [
            'label'   => 'PROD HARDWARE AVL',
            'options' => ['YET TO ORDER', 'AWAITING DELIVERY', 'AVAILABLE'],
            'default' => 'YET TO ORDER',
            'done'    => ['AVAILABLE'],
        ],
        'installHardware' => [
            'label'   => 'INSTAL HARDWARE PCKD',
            'options' => ['YET TO ORDER', 'AWAITING DELIVERY', 'PACKING PENDING', 'PACKED'],
            'default' => 'YET TO ORDER',
            'done'    => ['PACKED'],
        ],
        'docs' => [
            'label'   => 'PRODUCTION DOC SHARED',
            'options' => ['YET TO SHARE', 'SHARED'],
            'default' => 'YET TO SHARE',
            'done'    => ['SHARED'],
        ],
        'exceptions' => [
            'label'   => 'EXCEPTIONS INFORMED',
            'options' => ['YET TO SHARE', 'NOT APPLICABLE', 'INFORMED'],
            'default' => 'YET TO SHARE',
            'done'    => ['INFORMED', 'NOT APPLICABLE'],
        ],

        // ── 9th column (not in the workbook) — removed from the dashboard on
        // request (2026-10-21). Values already saved on orders are kept.
        'production' => [
            'enabled' => false,
            'label'   => 'PRODUCTION STATUS',
            'options' => ['YET TO START', 'PRODUCTION STARTED', 'PRODUCTION COMPLETED'],
            'default' => 'YET TO START',
            'done'    => ['PRODUCTION COMPLETED'],
        ],
        // ── Provisional columns — NOT approved, so switched off ──
        // 'enabled' => false hides a column everywhere; values already saved on
        // orders are kept. Do not enable without approval of options and messages.
        'dispatch' => [
            'enabled' => false,
            'label'   => 'DISPATCH STATUS',
            'options' => ['NOT READY', 'READY FOR DISPATCH', 'DISPATCHED'],
            'default' => 'NOT READY',
            'done'    => ['DISPATCHED'],
        ],
        'installation' => [
            'enabled' => false,
            'label'   => 'INSTALLATION STATUS',
            'options' => ['YET TO SCHEDULE', 'INSTALLATION SCHEDULED', 'INSTALLATION COMPLETED'],
            'default' => 'YET TO SCHEDULE',
            'done'    => ['INSTALLATION COMPLETED'],
        ],
    ],

    /*
    | WhatsApp drafts (click-to-chat). Nothing is ever sent automatically: after
    | a status is saved, the admin gets a wa.me link with the text prefilled and
    | sends it themselves.
    |
    | Only statuses listed in 'templates' produce a draft.
    */
    'whatsapp' => [
        // Prefix added to 10-digit Indian mobile numbers.
        'country_code' => env('WHATSAPP_DRAFT_COUNTRY_CODE', '91'),

        // Safety switch for testing: when set, EVERY draft is addressed to this
        // number instead of the customer's. Leave empty in production.
        'test_recipient' => env('WHATSAPP_DRAFT_TEST_RECIPIENT'),

        // PROJ STATUS COMM → approved message (COMMUNICATION.docx → Customer & Orders). Only these
        // statuses open a draft; every other status/value produces none. Placeholders are filled from
        // the order and a draft is never built with a missing value — the admin is told what to add:
        //   {customer_name} {project_name}   order's customer / project
        //   {amount}                         ADV RCVD: the advance (first payment); PART PAY RCVD: the latest payment
        //   {date}                           the order's installation date (asked for in the draft panel when missing)
        //   {feedback_link}                  google_review_url below
        // The approved texts carry their own sign-off ("Regards, Prestige Ventures – …").
        'templates' => [
            'comm' => [
                'QSHARE'         => $wa['order']['quotation_shared']['text'],
                'ADV RCVD'       => $wa['order']['advance_received']['text'],
                'PART PAY RCVD'  => $wa['order']['part_payment_received']['text'],
                'FULL PAY RCVD'  => $wa['order']['full_payment_received']['text'],
                'MATRL ARIVD'    => $wa['order']['material_arrived']['text'],
                'PROD STRTD'     => $wa['order']['production_started']['text'],
                'PRODUCTION COMPLETED' => $wa['order']['production_completed']['text'],
                'INST SCHD'      => $wa['order']['installation_scheduled']['text'],
                'INST STRTD'     => $wa['order']['installation_started']['text'],
                'HAND OVER'      => $wa['order']['handover_completed']['text'],
                'FEEDBACK REQ'   => $wa['order']['feedback_request']['text'],
                'INSTAL DELAY'   => $wa['order']['installation_delayed_internal']['text'],
                'INST POSTPONED' => $wa['order']['installation_postponed_customer']['text'],
                'INST RESCHD'    => $wa['order']['installation_rescheduled_customer']['text'],
            ],
            // PRODUCTION STATUS no longer opens a draft (PROD STRTD above is the
            // single production message).
        ],

        // Google review link for FEEDBACK REQ, from CNS_GOOGLE_REVIEW_URL
        // (Prestige Ventures: https://g.page/r/CSU2H9tOGNG0EBE/review). If it
        // is not set, FEEDBACK REQ saves the status but no draft is opened.
        'google_review_url' => env('CNS_GOOGLE_REVIEW_URL'),

        // Receivables / Archive → Send Statement and Receivables → Reminder: approved messages
        // (COMMUNICATION.docx → Receivables & Archive), pre-filled in the customer's WhatsApp chat
        // (click-to-chat) and offered with the statement PDF in the device's share sheet. The admin
        // sends them in WhatsApp; nothing is sent by the server.
        //   statement_template          balance due (also a written-off balance, shown as ₹0)
        //   statement_template_paid     fully paid
        //   statement_template_aborted  PROJECT ABORT: payments, refunds, net amount retained, balance
        //   reminder_template           payment reminder
        'statement_template' => $wa['receivables']['statement_balance_due']['text'],
        'statement_template_paid' => $wa['receivables']['statement_fully_paid']['text'],
        'statement_template_aborted' => $wa['receivables']['statement_aborted']['text'],
        'reminder_template' => $wa['receivables']['payment_reminder']['text'],

        // Statement messages for Send Statement. The click-to-chat workflow only
        // pre-fills a chat the admin sends by hand, so it is on by default.
        // Set CNS_STATEMENT_DRAFTS=false on the server to switch it off.
        'statement_drafts_enabled' => (bool) env('CNS_STATEMENT_DRAFTS', true),

        // Automatic sending of the statement PDF + message through the official
        // WhatsApp Business Cloud API (App\Services\WhatsAppService, credentials
        // in config/services.php: WHATSAPP_TOKEN, WHATSAPP_PHONE_NUMBER_ID).
        // Without credentials the admin sends manually (wa.me draft + PDF).
        // WhatsApp only allows free-form messages (document + caption) within
        // 24 hours of the customer's last message; outside that window an
        // approved template is required. Set WHATSAPP_STATEMENT_TEMPLATE to a
        // template with a DOCUMENT header and 5 body variables, in this order:
        // {{1}} customer name, {{2}} project name, {{3}} invoice amount,
        // {{4}} amount received, {{5}} outstanding amount.
        'statement_api' => [
            'template'          => env('WHATSAPP_STATEMENT_TEMPLATE'),
            'template_language' => env('WHATSAPP_STATEMENT_TEMPLATE_LANG', 'en'),
        ],
    ],

    // PROJ STATUS COMM colour rule (replaces the old "reset to NO every 4th
    // day"; the saved status is never changed):
    //   green — a status selected less than `fresh_hours` ago (timestamp set by
    //           the server when the status changes: om_orders.last_comm_change);
    //   red   — YET TO START / YET TO SHARE / NO, or the 4 days have passed.
    // `php artisan cns:reset-communication` (scheduled hourly in
    // routes/console.php) records each expiry on the server (last_comm_reset).
    'comm_colour' => [
        'status'       => 'comm',
        'fresh_hours'  => 96, // exactly 4 days
        'unset_values' => ['YET TO START', 'YET TO SHARE', 'NO'],
    ],

    // Closing statuses (never reset, off the active CNS board, timestamped in
    // completed_at): PROJECT COMPLETED archives the project once it is fully
    // paid; 'archive_values' (PROJECT ABORT) archive it immediately, with any
    // balance still recorded. Nothing is ever deleted. HAND OVER is a normal
    // communication status.
    'comm_reset' => [
        'status'         => 'comm',
        'stop_values'    => ['PROJECT COMPLETED', 'PROJECT ABORT'],
        'archive_values' => ['PROJECT ABORT'],
        'timezone'    => env('CNS_TIMEZONE', 'Asia/Kolkata'),
    ],
    'archive_after_days' => 0,

    // Orders/profiles whose ID starts with this are demo data (never sent a WhatsApp message).
    'demo_prefix' => 'PV-DEMO-',
];
