<?php

// The storefront and the admin dashboard are separate front-end apps; only they may call the API from a browser.
// Set CORS_ALLOWED_ORIGINS to a comma-separated list, e.g. https://shop.example.com,https://admin.example.com
return [
    'paths' => ['api/*', 'up'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_filter(array_map(
        fn ($origin) => rtrim(trim($origin), '/'),
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', env('FRONTEND_URL', 'http://localhost:3000')))
    ))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'Authorization', 'Accept', 'X-Requested-With', 'X-Cart-Token', 'X-Currency', 'X-Session-Id', 'X-Source', 'X-Consent', 'X-Socket-ID'],
    'exposed_headers' => ['X-Cart-Token'],
    'max_age' => 600,
    'supports_credentials' => false,   // bearer tokens, not cookies
];