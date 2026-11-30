<?php

return [
    // Manual confirmation is an explicit checkout flow; the order is not dispatchable until confirmed.
    'cod_mode' => env('CHECKOUT_COD_MODE', 'manual'),
    'cod_confirmation_hold_hours' => (int) env('CHECKOUT_COD_CONFIRMATION_HOLD_HOURS', 72),
    'bank_transfer_approved' => env('CHECKOUT_BANK_TRANSFER_APPROVED', false),
    'bank_transfer_instructions' => env('CHECKOUT_BANK_TRANSFER_INSTRUCTIONS'),
    'receipt_email_enabled' => env('CHECKOUT_RECEIPT_EMAIL_ENABLED', false),
    'receipt_email_mailer' => env('CHECKOUT_RECEIPT_EMAIL_MAILER'),
    'receipt_tracking_url' => env('CHECKOUT_RECEIPT_TRACKING_URL'),
    'custom_fitting_fee_minor' => 30000,
    'shipping_fee_minor' => 25000,
    'free_shipping_at_minor' => 500000,
    // Only set this after verifying operational delivery coverage with the courier.
    'delivery_cities' => env('CHECKOUT_DELIVERY_CITIES', ''),
];
