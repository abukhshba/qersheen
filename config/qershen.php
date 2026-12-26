<?php

return [
    'trial_days' => (int) env('QERSHEN_TRIAL_DAYS', 30),
    'default_currency' => 'EGP',
    'default_timezone' => 'Africa/Cairo',

    // The owner's own profile, created by OwnerSeeder (values live in .env only).
    'owner' => [
        'name' => env('QERSHEN_OWNER_NAME'),
        'email' => env('QERSHEN_OWNER_EMAIL'),
        'phone' => env('QERSHEN_OWNER_PHONE'),
        'password_hash' => env('QERSHEN_OWNER_PASSWORD_HASH'),
        'password' => env('QERSHEN_OWNER_PASSWORD'),
    ],

    'sync' => [
        'max_batch' => 500,
    ],

    'ai' => [
        // mock | any key you bind in AppServiceProvider (e.g. "openai", "anthropic", "gemini")
        'driver' => env('AI_DRIVER', 'mock'),
        'rate_limit_per_hour' => (int) env('AI_RATE_LIMIT_PER_HOUR', 20),
        'summary_cache_minutes' => (int) env('AI_SUMMARY_CACHE_MINUTES', 360),
    ],
];
