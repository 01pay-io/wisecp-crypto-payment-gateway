<?php
return [
    'meta' => ['name' => 'OnePay', 'version' => '1.6.1', 'logo' => 'logo.png'],
    'settings' => [
        'base_url'             => 'https://app.01pay.io',
        'api_key'              => '',
        'webhook_secret'       => '',
        'usd_rate'             => '',
        'order_prefix'         => 'wise-',
        'commission_rate'      => 0,
        'force_convert_to'     => 0,
        'accepted_countries'   => [],
        'unaccepted_countries' => [],
    ],
];
