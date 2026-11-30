<?php

return [
    'name' => env('SHOP_NAME', 'My Store'),
    'base_currency' => env('SHOP_BASE_CURRENCY', 'NGN'),
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    'timezone' => env('SHOP_TIMEZONE', 'UTC'),

    // Stock reservation windows
    'reservation_minutes_online' => (int) env('SHOP_RESERVATION_MINUTES', 30),
    'reservation_hours_transfer' => (int) env('SHOP_TRANSFER_WINDOW_HOURS', 48),
    'completed_after_days' => (int) env('SHOP_COMPLETE_AFTER_DAYS', 14),

    'media_disk' => env('SHOP_MEDIA_DISK', 'public'),
    'prices_include_tax' => (bool) env('SHOP_PRICES_INCLUDE_TAX', false),
    'strict_lazy' => (bool) env('SHOP_STRICT_LAZY', false),

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

    'paystack' => [
        'secret' => env('PAYSTACK_SECRET_KEY'),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
        'callback_url' => env('PAYSTACK_CALLBACK_URL'),
    ],

    // code => gateway class. Add Stripe/Flutterwave/etc here (one adapter + one payment_methods row).
    'payment_gateways' => [
        'paystack' => \App\Services\Payments\Gateways\PaystackGateway::class,
        'bank_transfer' => \App\Services\Payments\Gateways\BankTransferGateway::class,
        'manual' => \App\Services\Payments\Gateways\ManualGateway::class,   // staff-created orders (phone/cash/POS)
    ],

    // Live rate providers, tried in order. Zone rates are always the fallback.
    'shipping' => [
        'live_enabled' => (bool) env('SHIPPING_LIVE_ENABLED', false),
        'timeout' => (int) env('SHIPPING_TIMEOUT', 3),
        'cache_seconds' => (int) env('SHIPPING_CACHE_SECONDS', 300),
        'providers' => [
            'shippo' => \App\Services\Shipping\Providers\ShippoProvider::class,
        ],
        'shippo_token' => env('SHIPPO_API_TOKEN'),
        'origin' => [
            'name' => env('SHIP_FROM_NAME', 'Warehouse'),
            'street1' => env('SHIP_FROM_STREET', ''),
            'city' => env('SHIP_FROM_CITY', ''),
            'state' => env('SHIP_FROM_STATE', ''),
            'zip' => env('SHIP_FROM_ZIP', ''),
            'country' => env('SHIP_FROM_COUNTRY', 'NG'),
        ],
    ],
];
