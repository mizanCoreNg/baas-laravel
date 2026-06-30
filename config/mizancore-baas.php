<?php

declare(strict_types=1);

return [
    // Partner API key, sent as the X-Partner-Key header on every request.
    'api_key' => env('MIZANCORE_BAAS_API_KEY'),

    // 'test' (https://test-api.mizancore.ng/api/v1) or 'live' (https://api.mizancore.ng/api/v1).
    'environment' => env('MIZANCORE_BAAS_ENV', 'test'),

    // Optional explicit base-URL override (wins over `environment`).
    'base_url' => env('MIZANCORE_BAAS_BASE_URL'),

    // Shared secret used to verify inbound webhook X-Webhook-Signature headers.
    'webhook_secret' => env('MIZANCORE_BAAS_WEBHOOK_SECRET'),

    // Optional tenant id, sent as the X-Tenant-ID header (non-production).
    'tenant_id' => env('MIZANCORE_BAAS_TENANT_ID'),
];
