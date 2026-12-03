<?php

/*
 * Cross-Origin Resource Sharing for the API (production cleanup, 2026-12-03).
 *
 * Only the Fenestro web app's own origins may call /api/* from a browser. Laravel's default (no config/cors.php)
 * allowed every origin. Set CORS_ALLOWED_ORIGINS on the server (comma-separated, scheme + host, no trailing
 * slash) to override the list below. Local development origins (localhost / 127.0.0.1, any port) are allowed
 * only when APP_ENV is local or testing. Authentication uses Bearer tokens, not cookies, so credentials stay off.
 */

$origins = array_values(array_filter(array_map('trim', explode(',', (string) env(
    'CORS_ALLOWED_ORIGINS',
    'https://prestigeventures.co.in,https://www.prestigeventures.co.in,https://dev.prestigeventures.co.in'
)))));

$local = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => $local ? ['#^http://(localhost|127\.0\.0\.1)(:\d+)?$#'] : [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 3600,

    'supports_credentials' => false,

];
