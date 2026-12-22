<?php

/*
| Cross-Origin Resource Sharing for the React frontend.
| The API authenticates with Bearer tokens, not cookies, so credentials are
| not needed. Allowed origins come from FRONTEND_URLS in .env.
*/

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    // Parsed here rather than via config('ecocycle.*'): config files load
    // alphabetically, so ecocycle.php is not available yet.
    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('FRONTEND_URLS', 'http://localhost:5173,http://127.0.0.1:5173'))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With'],

    'exposed_headers' => ['X-RateLimit-Limit', 'X-RateLimit-Remaining', 'Retry-After'],

    'max_age' => 3600,

    'supports_credentials' => false,

];
