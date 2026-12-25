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
        'api' => (int) env('API_RATE_LIMIT', 240),
        'auth' => (int) env('AUTH_RATE_LIMIT', 5),
        'verification' => (int) env('VERIFICATION_RATE_LIMIT', 6),
        'password_reset' => (int) env('PASSWORD_RESET_RATE_LIMIT', 5),
    ],

    // Reverse geocoding (OpenStreetMap Nominatim, server-side). Nominatim's policy
    // requires a User-Agent that identifies the application; set a contact URL or
    // address in production via GEOCODING_USER_AGENT.
    'geocoding' => [
        'reverse_url' => env('GEOCODING_REVERSE_URL', 'https://nominatim.openstreetmap.org/reverse'),
        // Address → map point (the address form places the pin from what is typed).
        'search_url' => env('GEOCODING_SEARCH_URL', 'https://nominatim.openstreetmap.org/search'),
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

    /*
    | Rewards and impact (dashboard, /rewards, /my-waste).
    | levels: points needed for each level, lowest first.
    | co2_kg_per_kg_recycled: a rough average used to estimate CO2 saved by recycling
    | (mixed household recyclables). Replace it with your own figure if you have one.
    */
    'rewards' => [
        'levels' => [
            ['name' => 'Seedling', 'points' => 0],
            ['name' => 'Sprout', 'points' => 100],
            ['name' => 'Sapling', 'points' => 250],
            ['name' => 'Tree', 'points' => 500],
            ['name' => 'Forest', 'points' => 1000],
            ['name' => 'Earth Guardian', 'points' => 2500],
        ],
    ],

    'impact' => [
        'co2_kg_per_kg_recycled' => (float) env('CO2_KG_PER_KG_RECYCLED', 1.5),
        // Rough everyday equivalents shown on the Impact page (estimates, not measurements):
        // CO2 one young tree absorbs in a year, and CO2 per km of an average petrol car.
        'tree_co2_kg_per_year' => (float) env('TREE_CO2_KG_PER_YEAR', 21),
        'car_co2_kg_per_km' => (float) env('CAR_CO2_KG_PER_KM', 0.12),
    ],

    /*
    | Vehicle management (STEP 12).
    | block_expired_documents: an expired registration or insurance blocks NEW assignments
    |   (pickups, cleanups, collector handover). Existing assignments stay, with a warning.
    | required_documents: a missing one is a warning only.
    | reminder_days_before / overdue_repeat_days: when expiry reminders go out; email from
    |   email_from_days before expiry, the assigned collector is told from collector_from_days.
    | cleanup_block_hours: how long a cleanup job keeps its vehicle busy from its start time.
    */
    'vehicles' => [
        'block_expired_documents' => (bool) env('VEHICLE_BLOCK_EXPIRED_DOCUMENTS', true),
        'required_documents' => ['registration', 'insurance'],
        'expiring_soon_days' => (int) env('VEHICLE_EXPIRING_SOON_DAYS', 30),
        'reminder_days_before' => [30, 14, 7, 1],
        'overdue_repeat_days' => 7,
        'email_from_days' => 7,
        'collector_from_days' => 7,
        'cleanup_block_hours' => 3,
        'log_correction_hours' => 24,
        'max_upload_kb' => 5120,
        'file_link_minutes' => 10,
    ],

    /*
    | Collection routes (STEP 13). Distances and times are ESTIMATES: straight-line distance
    | × road_factor, at average_speed_kmh, plus service_minutes per stop. They do not use real
    | roads or traffic (a road-network calculator can replace RouteDistanceCalculator later).
    | on_time_tolerance_minutes: an arrival this far outside the pickup slot still counts as on time.
    | Live location (collector's phone browser only): positions older than position_max_age_seconds,
    |   less accurate than position_max_accuracy_m or outside bangladesh_bounds are refused; one is
    |   kept per route and deleted after position_retention_hours. Older than position_stale_minutes
    |   shows "Location not updated recently". near_notice_minutes: the resident is told once.
    */
    'routes' => [
        'road_factor' => (float) env('ROUTE_ROAD_FACTOR', 1.3),
        'average_speed_kmh' => (float) env('ROUTE_AVERAGE_SPEED_KMH', 20),
        'service_minutes' => (int) env('ROUTE_SERVICE_MINUTES', 6),
        'max_stops' => (int) env('ROUTE_MAX_STOPS', 60),
        'on_time_tolerance_minutes' => (int) env('ROUTE_ON_TIME_TOLERANCE_MINUTES', 10),
        'position_min_interval_seconds' => 20,
        'position_max_age_seconds' => (int) env('ROUTE_POSITION_MAX_AGE_SECONDS', 120),
        'position_max_accuracy_m' => (int) env('ROUTE_POSITION_MAX_ACCURACY_M', 150),
        'position_stale_minutes' => 3,
        'position_retention_hours' => 2,
        'near_notice_minutes' => 15,
        // [south, west, north, east] around Bangladesh, with a small margin.
        'bangladesh_bounds' => [20.5, 88.0, 26.7, 92.75],
        // Per user, per minute. Separate from the general `api` limit (position updates and polling).
        'position_rate_per_minute' => (int) env('ROUTE_POSITION_RATE_LIMIT', 10),
        'live_rate_per_minute' => (int) env('ROUTE_LIVE_RATE_LIMIT', 30),
    ],

    /*
    | Smart bins (STEP 14). People enter every value; there are no sensors.
    | Conditions by fill level: almost_full from `almost_full` %, full from `full` %, overflowing
    | at `overflowing` % (or when a person reports it). "Needs emptying" = in use and at least
    | almost full, or overflowing. nearby_warning_meters: registering a bin this close to another
    | warns (does not block).
    */
    'smart_bins' => [
        'almost_full' => (int) env('BIN_ALMOST_FULL_PERCENT', 80),
        'full' => (int) env('BIN_FULL_PERCENT', 95),
        'overflowing' => 100,
        'nearby_warning_meters' => (int) env('BIN_NEARBY_WARNING_METERS', 20),
        // A reading may be up to this many minutes "in the future" (phone clocks drift).
        'future_tolerance_minutes' => 2,
        'max_photo_kb' => 5120,
        'file_link_minutes' => 10,
        // Collector "nearby" list radius.
        'nearby_radius_km' => (float) env('BIN_NEARBY_RADIUS_KM', 3),
        // Per user, per minute / hour.
        'update_rate_per_minute' => (int) env('BIN_UPDATE_RATE_LIMIT', 30),
        'upload_rate_per_minute' => 10,
    ],

    // STEP 15: bin monitoring. Information comes from people and past readings only.
    'bin_monitoring' => [
        // "No recent update": the last real reading is older than this (a bin may set its own).
        'stale_after_hours' => (int) env('BIN_STALE_AFTER_HOURS', 48),
        // Residents' "bin is full" reports.
        'resident_daily_report_limit' => (int) env('BIN_RESIDENT_DAILY_REPORTS', 10),
        'resident_far_warning_meters' => 200,
        'resident_nearby_radius_km' => 2,
        // A collector confirming or rejecting a resident report must be this close to the bin.
        'collector_confirm_radius_meters' => 200,
        // Collector "Quick update" list.
        'quick_update_radius_km' => 3,
        'quick_update_limit' => 50,
        // The dashboard's "Needs attention": also bins expected full within this many hours.
        'expected_full_within_hours' => 24,
        'refresh_seconds' => 60,

        // BinFillEstimator (see bin-monitoring.md for the formula and an example).
        'estimate' => [
            'method' => 'median-rate-v1',
            'history_days' => 60,
            'min_periods' => 3,
            'min_readings' => 6,
            'min_period_hours' => 1,
            // A drop of at least this many points between two readings starts a new fill period.
            'drop_points' => 15,
            'max_reading_age_days' => 14,
            // spread = (upper quartile - lower quartile) / median of the period rates.
            'confidence' => [
                'high' => ['periods' => 6, 'spread' => 0.35, 'max_age_hours' => 24],
                'medium' => ['periods' => 4, 'spread' => 0.75, 'max_age_hours' => 72],
            ],
        ],

        'inspection' => [
            'default_every_days' => 14,
            'max_every_days' => 365,
            'bulk_limit' => 500,
        ],
    ],

    // STEP 18: recycling management (submissions, receiving, grading). Weights are kg.
    'recycling' => [
        'timezone' => 'Asia/Dhaka',
        'max_items' => 10,
        'max_photos_per_item' => 3,
        'max_photo_kb' => 5120,
        // A drop-off that did not arrive expires this many days after its planned date.
        'expire_after_days' => (int) env('RECYCLING_EXPIRE_AFTER_DAYS', 7),
        // At most this many open (draft, submitted, accepted, received) submissions per resident.
        'max_open_per_resident' => (int) env('RECYCLING_MAX_OPEN_SUBMISSIONS', 5),
        'max_days_ahead' => 30,
        // Received weight differs from the resident's kg estimate by more than this: staff confirm.
        'weight_difference_confirm_percent' => 50,
        // Nearest-center suggestions.
        'suggestion_radius_km' => 25,
        'suggestion_limit' => 5,
        // Photo check: a detected item of another category at or above this confidence = "mixed".
        'mixed_min_confidence' => 0.5,
        // Categories residents cannot submit here yet (Steps 24 and 25).
        'blocked_category_slugs' => ['hazardous', 'e-waste'],
        // Show the AI grade suggestion only after staff chose a grade (avoids influencing them).
        'suggestion_after_choice' => (bool) env('RECYCLING_SUGGESTION_AFTER_CHOICE', true),
        // Grading model training starts to make sense from about this many centre photos per grade
        // and material (a starting point, not a promise of quality).
        'grading_min_photos_per_grade' => 200,
        // Step 18 follow-up: the target per material AND grade before a grader is trained: photos, lots (one bag,
        // bale or submission each) and different places. Progress is shown on the admin accuracy page.
        'grading_target' => ['photos' => 200, 'lots' => 50, 'places' => 3],
    ],

    // STEP 19: waste bank (BDT). Money is always a decimal string worked out with bcmath.
    'waste_bank' => [
        'timezone' => 'Asia/Dhaka',
        'currency' => 'BDT',
        // Material prices: warn (and ask to confirm) when a new price differs from the old one by more than this.
        'price_change_warn_percent' => 50,
        'price_history_days' => 30,
        // Deposits: completed submissions received on or after this Dhaka date are paid. Empty = the
        // automatic deposits (listener and hourly catch-up) are switched off, so nothing old is paid by surprise.
        'deposits_from' => env('WASTE_BANK_DEPOSITS_FROM'),
        // A deposit above this total waits for an admin before it is credited.
        'review_above' => env('WASTE_BANK_REVIEW_ABOVE', '5000.00'),
        // Admin adjustments and reversals above this need a second admin.
        'second_approval_above' => env('WASTE_BANK_SECOND_APPROVAL_ABOVE', '1000.00'),
        // Points: per accepted kg, times the grade factor; lines are added, then rounded down.
        'points' => [
            'per_kg' => '10',
            'grade_factor' => ['A' => '1.2', 'B' => '1.0', 'C' => '0.5'],
        ],
        // Redemptions (Part C). Staff pay by hand: cash at a center, or a mobile wallet / bank transfer outside the app.
        'redemption' => [
            'min' => env('WASTE_BANK_REDEEM_MIN', '100.00'),
            'max_per_day' => env('WASTE_BANK_REDEEM_MAX_PER_DAY', '5000.00'),
            'max_open' => 1,
            'two_person_above' => env('WASTE_BANK_TWO_PERSON_ABOVE', '1000.00'),
            'expire_after_days' => 14,
            'cash_code_hours' => 48,
            'cash_code_max_tries' => 5,
        ],
        // Monthly statements (Part D): last month's, on the 1st at this time (Dhaka).
        'statements' => [
            'run_at' => '02:00',
            'disk' => 'local',
            'folder' => 'waste-bank/statements',
        ],
    ],

    // STEP 20: recycling marketplace and reuse board. No money moves through the app: buyer and
    // seller pay each other directly and the app only records it (online payments: Step 51).
    'marketplace' => [
        'timezone' => 'Asia/Dhaka',
        // Materials that may not be traded here (hazardous, medical and e-waste have their own steps).
        'blocked_category_slugs' => ['hazardous', 'e-waste', 'medical', 'organic', 'general-waste'],
        'listing_days' => 30,
        'max_photos' => 6,
        'max_photo_kb' => 5120,
        // Show prices more than this far from the Step 19 reference with a warning (never blocked).
        'price_warn_percent' => 50,
        // Public location: rounded to 2 decimals (about 1 km); the exact place never leaves the API.
        'public_location_decimals' => 2,
        'verification_years' => 1,
        'verification_warn_days' => 30,
        'max_documents' => 4,
        'max_document_kb' => 10240,
    ],

    // STEP 20: reports, moderation and the automatic text check (shared by marketplace and reuse board).
    'moderation' => [
        // Hide a post after reports from this many different people, until staff check it.
        'auto_hide_reports' => (int) env('MODERATION_AUTO_HIDE_REPORTS', 3),
        // Reports from accounts younger than this do not count towards hiding.
        'min_account_days' => 7,
        'reasons' => ['unsafe', 'fake', 'asks_money', 'not_allowed', 'spam', 'offensive', 'other'],
        'suspend_days_default' => 14,
        // Automatic text check: points at which a text waits for review.
        'text_review_points' => 2,
        'burst_posts' => 5,
        'burst_minutes' => 10,
        'duplicate_hours' => 24,
    ],

    // STEP 17: recycling center management.
    'recycling_centers' => [
        'timezone' => 'Asia/Dhaka',
        // These waste categories need an admin before a center shows them as accepted.
        'approval_category_slugs' => ['hazardous', 'e-waste', 'medical'],
        // A manager's change to these fields of a verified center waits for an admin.
        'approval_fields' => ['name', 'registration_number', 'license_number', 'license_expires_on', 'division', 'district', 'upazila', 'area', 'street_address', 'latitude', 'longitude'],
        'license_warning_days' => 30,
        'capacity_warning_percent' => 80,
        'search_radius_km' => 25,
        'max_search_radius_km' => 100,
        'max_photo_kb' => 5120,
        'max_license_kb' => 10240,
        'review_max_chars' => 1000,
        'reply_max_chars' => 1000,
    ],

    // STEP 16: smart bin alerts and bin collection tasks. Level limits are the smart_bins ones
    // above (almost_full, full, overflowing): they are not repeated here.
    'bin_alerts' => [
        // A level alert is resolved only once the level is this many points below its limit.
        'clear_margin' => 5,
        // More than burst_count alerts within burst_minutes: one combined message instead.
        'burst_count' => 5,
        'burst_minutes' => 10,
        // Overflow not acknowledged after these hours: one reminder each, then stop.
        'overflow_reminder_hours' => [2, 6],
        // Daily summary email (full, damaged, no recent update), collection timezone.
        'summary_time' => env('BIN_ALERT_SUMMARY_TIME', '08:00'),
        // Defaults per alert type. Overflow in-app can't be switched off. Email: overflow at once,
        // the others in the daily summary (almost full is on the alerts page only).
        'defaults' => [
            'almost_full' => ['in_app' => false, 'email' => false],
            'full' => ['in_app' => true, 'email' => true],
            'overflow' => ['in_app' => true, 'email' => true],
            'no_recent_update' => ['in_app' => true, 'email' => true],
            'damaged' => ['in_app' => true, 'email' => true],
        ],

        'tasks' => [
            // approve: staff approve each automatic task; automatic: ready to plan at once.
            'mode' => env('BIN_TASK_MODE', 'approve'),
            'full' => ['priority' => 'high', 'due_hours' => 24],
            'overflow' => ['priority' => 'urgent', 'due_hours' => 6],
            'service_minutes' => 8,
            // Estimated load = capacity (litres) × level × kg per litre, by waste category slug.
            'kg_per_litre' => [
                'default' => 0.25,
                'organic' => 0.55,
                'plastic' => 0.05,
                'paper' => 0.1,
                'glass' => 0.4,
                'metal' => 0.3,
                'e-waste' => 0.35,
                'hazardous' => 0.3,
                'construction' => 0.9,
                'general-waste' => 0.25,
            ],
            'max_photo_kb' => 5120,
        ],
    ],

];
