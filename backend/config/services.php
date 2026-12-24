<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // AI photo analysis service (ml/service, STEP 08b). Empty URL or token = analysis off.
    'vision' => [
        'url' => env('VISION_URL'),
        'token' => env('VISION_TOKEN'),
        'timeout' => (int) env('VISION_TIMEOUT', 30),
        'queue' => env('VISION_QUEUE', 'vision'),
        // Below this confidence the AI says "not sure" instead of naming a category.
        // 0.85 measured on 891 held-out photos: shown answers ~98% correct, ~74% of photos answered.
        'confident_threshold' => (float) env('VISION_CONFIDENT_THRESHOLD', 0.85),
        // STEP 18: grade suggestions (A / B / C) from an optional trained grading model
        // (ml/models/waste_grader.onnx). Off until a model is trained, installed and switched on.
        'grading_enabled' => (bool) env('VISION_GRADING_ENABLED', false),
        'grade_threshold' => (float) env('VISION_GRADE_THRESHOLD', 0.80),
    ],

];
