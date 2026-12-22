<?php

/*
| EcoCycle application settings. Read with config('ecocycle.*'); never call
| env() outside config files, so `php artisan config:cache` keeps working.
*/

return [

    'api_version' => 'v1',

    'frontend_urls' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('FRONTEND_URLS', 'http://localhost:5173,http://127.0.0.1:5173'))
    ))),

    'auth' => [
        // Minutes a token issued by login/register/refresh stays valid.
        'token_ttl' => (int) env('AUTH_TOKEN_TTL', 1440),
        // Minutes a token stays valid when the user logs in with "remember me".
        'remember_token_ttl' => (int) env('AUTH_REMEMBER_TOKEN_TTL', 43200),
    ],

    'rate_limits' => [
        'api' => (int) env('API_RATE_LIMIT', 60),
        'auth' => (int) env('AUTH_RATE_LIMIT', 5),
    ],

    'pagination' => [
        'default_per_page' => 15,
        'max_per_page' => 100,
    ],

    'super_admin' => [
        'name' => env('SUPER_ADMIN_NAME', 'EcoCycle Super Admin'),
        'email' => env('SUPER_ADMIN_EMAIL'),
        'password' => env('SUPER_ADMIN_PASSWORD'),
    ],

];
