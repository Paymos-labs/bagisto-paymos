<?php

declare(strict_types=1);

return [
    'paymos' => [
        'code'        => 'paymos',
        'title'       => 'Paymos Crypto Payments',
        'description' => 'Pay with USDT, USDC, USD1, DAI, or gold-backed XAUT via Paymos Hosted Checkout.',
        'class'       => \Paymos\Bagisto\Payment\Paymos::class,
        'active'      => false,
        'sort'        => 5,
    ],
];
