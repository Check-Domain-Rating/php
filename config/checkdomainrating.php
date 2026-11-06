<?php

return [
    // Your key from https://checkdomainrating.com/account. It starts with "cdr_".
    'api_key' => env('CHECKDOMAINRATING_API_KEY'),

    // Only change this to point at a test server.
    'base_url' => env('CHECKDOMAINRATING_BASE_URL', 'https://checkdomainrating.com/api/v1'),

    // Tries after a short "rate_limited" reply or a 502, 503 or 504.
    'max_retries' => (int) env('CHECKDOMAINRATING_MAX_RETRIES', 2),

    // The longest single wait, in seconds, before trying again.
    'max_retry_wait' => (int) env('CHECKDOMAINRATING_MAX_RETRY_WAIT', 60),
];
