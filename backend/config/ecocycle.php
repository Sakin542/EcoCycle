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

    // Duplicate detection for waste reports (STEP 09). Only suggests pairs for staff to review.
    'duplicates' => [
        // Reports this close (metres) are "nearby".
        'distance_meters' => (float) env('DUPLICATE_DISTANCE_METERS', 150),
        // Similar descriptions are looked for this far out (metres).
        'text_radius_meters' => (float) env('DUPLICATE_TEXT_RADIUS_METERS', 2000),
        // Only reports submitted within this many days of each other are compared.
        'window_days' => (int) env('DUPLICATE_WINDOW_DAYS', 30),
        // 0..1 normalised word overlap that counts as a similar description.
        'text_threshold' => (float) env('DUPLICATE_TEXT_THRESHOLD', 0.45),
        // Pairs scoring below this (0..1) are not stored as suggestions.
        'min_score' => (float) env('DUPLICATE_MIN_SCORE', 0.35),
        'max_suggestions' => 10,
    ],

    // Cleanup assignments and their photo evidence (STEP 09).
    'cleanup' => [
        'max_photos_per_type' => 10,
        'max_photo_kb' => 5120,
    ],

    // Waste collection scheduling (STEP 10). Dates are service dates in `timezone`;
    // timestamps are stored in the app timezone (UTC) and shown in `timezone`.
    'collection' => [
        'timezone' => env('COLLECTION_TIMEZONE', 'Asia/Dhaka'),
        // Time slots must lie inside these operating hours.
        'operating_hours' => [
            'start' => env('COLLECTION_HOURS_START', '07:00'),
            'end' => env('COLLECTION_HOURS_END', '20:00'),
        ],
        // A slot can be booked until this many hours before it starts.
        'min_lead_hours' => (int) env('COLLECTION_MIN_LEAD_HOURS', 2),
        // ... and at most this many days ahead.
        'max_days_ahead' => (int) env('COLLECTION_MAX_DAYS_AHEAD', 60),
        // Dates with no collections at all (Y-m-d, comma separated), e.g. public holidays.
        'holidays' => array_values(array_filter(array_map('trim', explode(',', (string) env('COLLECTION_HOLIDAYS', ''))))),
        // Workload limits per collector.
        'collector_max_per_slot' => (int) env('COLLECTOR_MAX_PER_SLOT', 4),
        'collector_max_per_day' => (int) env('COLLECTOR_MAX_PER_DAY', 16),
        // Automatic proof-photo checks (STEP 11): how far from the address and how old a photo may be.
        'proof_max_distance_meters' => (int) env('PROOF_MAX_DISTANCE_METERS', 300),
        'proof_max_age_hours' => (int) env('PROOF_MAX_AGE_HOURS', 24),
        // Rough weight per unit when checking vehicle capacity for non-kg quantities.
        'kg_per_item' => 5.0,
        'kg_per_liter' => 1.0,
    ],

    // Recurring pickups (STEP 10): `ecocycle:generate-recurring-pickups` runs daily.
    'recurring_pickups' => [
        // Requests are created this many days before the pickup date.
        'generate_days_ahead' => (int) env('RECURRING_GENERATE_DAYS_AHEAD', 3),
        // When the preferred slot is full or closed: 'next_slot' tries the other active slots
        // that day, 'skip' records the occurrence as skipped.
        'on_unavailable' => env('RECURRING_ON_UNAVAILABLE', 'next_slot'),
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
