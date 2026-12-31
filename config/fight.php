<?php

declare(strict_types=1);

return [
    'bootstrap' => [
        'system_id'     => env('FIGHT_BOOTSTRAP_SYSTEM_ID'),
        'fresh_install' => env('FIGHT_BOOTSTRAP_FRESH_INSTALL', false)
    ],
    'security'  => [
        'hmac'   => [
            'public'         => env('FIGHT_HMAC_PUBLIC'),
            'private'        => env('FIGHT_HMAC_PRIVATE'),
            'time_tolerance' => (int) env('FIGHT_HMAC_TIME_TOLERANCE', 300)
        ],
        'access' => [
            'issuer'         => env('FIGHT_ACCESS_ISSUER'),
            'audience'       => env('FIGHT_ACCESS_AUDIENCE'),
            'active'         => env('FIGHT_ACCESS_ACTIVE_KEY'),
            'previous'       => env('FIGHT_ACCESS_PREVIOUS_KEY'),
            'last_issued_at' => env('FIGHT_ACCESS_LAST_ISSUED_AT')
        ],
        'csrf'   => env('FIGHT_ACCOUNT_CSRF_KEY'),
        'jwt'    => [
            'secret'    => env('FIGHT_JWT_SECRET'),
            'algorithm' => env('FIGHT_JWT_ALGORITHM', 'HS256')
        ]
    ]
];
