<?php

declare(strict_types=1);

return [
    [
        'key'    => 'sales.payment_methods.paymos',
        'name'   => 'Paymos',
        'info'   => 'Accept USDT, USDC, USD1, DAI, and gold-backed XAUT across 13 mainnet networks via Paymos Hosted Checkout. Provision Sandbox and Live credentials with One-Click Connect at /admin/paymos/connect — no manual keys or secrets required.',
        'sort'   => 5,
        'fields' => [
            [
                'name'          => 'title',
                'title'         => 'Title',
                'type'          => 'text',
                'default_value' => 'Paymos Crypto Payments',
                'validation'    => 'required',
                'channel_based' => true,
                'locale_based'  => true,
            ],
            [
                'name'          => 'description',
                'title'         => 'Description',
                'type'          => 'textarea',
                'default_value' => 'Pay securely with USDT, USDC, USD1, DAI, or gold-backed XAUT on Paymos Hosted Checkout.',
                'channel_based' => true,
                'locale_based'  => true,
            ],
            [
                'name'          => 'active',
                'title'         => 'Status',
                'type'          => 'boolean',
                'default_value' => false,
                'channel_based' => true,
                'locale_based'  => false,
            ],
            [
                'name'          => 'mode',
                'title'         => 'Mode',
                'type'          => 'select',
                'default_value' => 'sandbox',
                'info'          => 'Use Sandbox for test payments, then switch to Live for real orders. Connect or reconnect your Paymos project at /admin/paymos/connect.',
                'options'       => [
                    [
                        'title' => 'Sandbox',
                        'value' => 'sandbox',
                    ],
                    [
                        'title' => 'Live',
                        'value' => 'live',
                    ],
                ],
                'channel_based' => true,
                'locale_based'  => false,
            ],
            [
                'name'          => 'sort',
                'title'         => 'Sort Order',
                'type'          => 'select',
                'default_value' => 5,
                'options'       => [
                    ['title' => '1', 'value' => 1],
                    ['title' => '2', 'value' => 2],
                    ['title' => '3', 'value' => 3],
                    ['title' => '4', 'value' => 4],
                    ['title' => '5', 'value' => 5],
                    ['title' => '6', 'value' => 6],
                    ['title' => '7', 'value' => 7],
                    ['title' => '8', 'value' => 8],
                    ['title' => '9', 'value' => 9],
                    ['title' => '10', 'value' => 10],
                ],
                'channel_based' => true,
                'locale_based'  => false,
            ],
        ],
    ],
];
