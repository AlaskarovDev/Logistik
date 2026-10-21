<?php

// First-run bootstrap values. Read through config() so they survive `config:cache`.
return [
    'seed' => [
        'platform_email' => env('SEED_PLATFORM_EMAIL', 'platform@qslogistics.local'),
        'platform_password' => env('SEED_PLATFORM_PASSWORD'),
        'demo_tenant' => (bool) env('SEED_DEMO_TENANT', false),
        'demo_email' => env('SEED_DEMO_EMAIL', 'admin@demo.local'),
        'demo_password' => env('SEED_DEMO_PASSWORD'),
    ],
];
