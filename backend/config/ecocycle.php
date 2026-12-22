<?php

/*
| EcoCycle application settings. Read with config('ecocycle.*'); never call
| env() outside config files, so `php artisan config:cache` keeps working.
*/

return [

    'api_version' => 'v1',

    // Base URL of the React app; email links (verify, reset password) point here.
    'frontend_app_url' => rtrim((string) env('FRONTEND_APP_URL', 'http://localhost:5173'), '/'),

    'frontend_urls' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('FRONTEND_URLS', 'http://localhost:5173,http://127.0.0.1:5173'))
    ))),

    'auth' => [
        // Minutes a token issued by login/register/refresh stays valid.
        'token_ttl' => (int) env('AUTH_TOKEN_TTL', 1440),
        // Minutes a token stays valid when the user logs in with "remember me".
        'remember_token_ttl' => (int) env('AUTH_REMEMBER_TOKEN_TTL', 10080),
        // Minutes an email verification link stays valid.
        'verification_link_ttl' => (int) env('VERIFICATION_LINK_TTL', 60),
    ],

    'rate_limits' => [
        'api' => (int) env('API_RATE_LIMIT', 60),
        'auth' => (int) env('AUTH_RATE_LIMIT', 5),
        'verification' => (int) env('VERIFICATION_RATE_LIMIT', 6),
        'password_reset' => (int) env('PASSWORD_RESET_RATE_LIMIT', 5),
    ],

    // Reverse geocoding (OpenStreetMap Nominatim, server-side). Nominatim's policy
    // requires a User-Agent that identifies the application; set a contact URL or
    // address in production via GEOCODING_USER_AGENT.
    'geocoding' => [
        'reverse_url' => env('GEOCODING_REVERSE_URL', 'https://nominatim.openstreetmap.org/reverse'),
        'user_agent' => env('GEOCODING_USER_AGENT', 'EcoCycle/1.0 (development)'),
    ],

    'pagination' => [
        'default_per_page' => 15,
        'max_per_page' => 100,
    ],

    // Local-only test accounts (DevelopmentUserSeeder).
    'dev_seed_password' => env('DEV_SEED_PASSWORD'),

    'super_admin' => [
        'name' => env('SUPER_ADMIN_NAME', 'EcoCycle Super Admin'),
        'email' => env('SUPER_ADMIN_EMAIL'),
        'password' => env('SUPER_ADMIN_PASSWORD'),
    ],

];
