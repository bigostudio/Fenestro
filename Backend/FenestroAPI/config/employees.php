<?php

/*
|--------------------------------------------------------------------------
| Insights → Employee Records & Payroll
|--------------------------------------------------------------------------
| Admin only (routes/api.php, admin middleware). Payroll rules live in App\Support\Payroll.
*/

return [
    // Employee IDs: PV-EID-001, PV-EID-002 … (serial only goes up; an ID is never reused).
    'id_prefix' => env('EMPLOYEE_ID_PREFIX', 'PV-EID'),

    // Days of the week that are never working days (0 = Sunday). Sundays are holidays for payroll.
    'weekly_off' => [0],

    // Admins (e-mail addresses, comma-separated) who may view or change full Aadhaar / PAN numbers and
    // download reports with them unmasked. Empty = every admin. Everyone else sees the masked values only.
    'sensitive_admins' => array_values(array_filter(array_map('trim', explode(',', (string) env('EMPLOYEE_SENSITIVE_ADMINS', ''))))),

    'payment_modes' => ['Cash', 'UPI', 'Bank Transfer', 'Cheque'],

    'blood_groups' => ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'],

    // Employee photo: PNG or JPG / JPEG, at most this many kilobytes, stored on the private disk (never public).
    'photo_max_kb' => 2048,
    'photo_dir' => 'employee-photos',
];
