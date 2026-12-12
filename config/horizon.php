<?php

declare(strict_types=1);

return [
    // Do not expose queue diagnostics on the application host.
    'middleware'   => ['can:viewHorizon'],
    'use'          => 'default',
    'defaults'     => [
        'invitations' => [
            'connection'   => 'redis',
            'queue'        => ['default'],
            'balance'      => 'simple',
            'maxProcesses' => max(1, (int) env('HORIZON_WORKERS', 1)),
            'maxJobs'      => 1,
            'tries'        => 1,
            'timeout'      => 30
        ]
    ],
    'environments' => [
        '*'          => ['invitations' => []],
        'production' => ['invitations' => []],
        'local'      => ['invitations' => []]
    ]
];
