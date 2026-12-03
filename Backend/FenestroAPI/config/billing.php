<?php

/*
 * Invoice & Quotation (2026-11-20). Documents are made from an uploaded e-Way Bill PDF and printed in
 * the Prestige Ventures I66 layout. The PDF itself is drawn in the admin page (jsPDF, like the other Prestige PDFs);
 * the server validates, stores the document data and recalculates every amount.
 */
return [
    // Our GSTIN: an uploaded e-Way Bill whose "From" GSTIN differs is flagged (it is not our supply).
    'seller_gstin' => env('BILLING_SELLER_GSTIN', '29ABEFP1722H1ZA'),

    // Largest e-Way Bill PDF the admin page will read, in KB. The PDF is read in the browser and never stored on the
    // server: only the values read from it, its file name and its SHA-256 fingerprint are saved.
    'source_max_kb' => (int) env('BILLING_SOURCE_MAX_KB', 10240),

    // GST rates an admin can choose (percent). CGST and SGST are each half of the GST rate; IGST is the full rate.
    'gst_rates' => [0, 0.125, 1.5, 2.5, 6, 9, 14, 20],
    'igst_rates' => [0, 0.25, 3, 5, 12, 18, 28, 40],

    // Document numbers: letters, digits, "/" and "-" (e.g. INV-101, PV/24-25/091, Q-12).
    'number_pattern' => '/^[A-Za-z0-9][A-Za-z0-9\/\-]{0,29}$/',

    'max_lines' => 60,
];
