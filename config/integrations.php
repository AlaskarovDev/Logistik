<?php

return [
    // On-prem installs may need to call an ERP on the LAN.
    'allow_private_webhooks' => (bool) env('QSL_ALLOW_PRIVATE_WEBHOOKS', false),
    'allow_insecure_webhooks' => (bool) env('QSL_ALLOW_INSECURE_WEBHOOKS', false),
    'webhook_timeout' => (int) env('QSL_WEBHOOK_TIMEOUT', 10),

    // Batch endpoint limits.
    'max_batch' => 500,

    // Idempotency keys are kept this many hours.
    'idempotency_ttl_hours' => 48,

    'routing' => [
        'vroom_url' => env('VROOM_URL'),
        'osrm_url' => env('OSRM_URL'),
    ],
];
