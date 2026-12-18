<?php

return [
    // Do not enable this adapter outside a local or testing application.
    'enabled' => env('SMS_STRIPE_TEST_ENABLED', false) === true,
    'school_id' => env('SMS_STRIPE_TEST_SCHOOL_ID'),
    'secret_key' => (string) env('SMS_STRIPE_TEST_SECRET_KEY', ''),
    'webhook_secret' => (string) env('SMS_STRIPE_TEST_WEBHOOK_SECRET', ''),
];
