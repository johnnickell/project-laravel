<?php

declare(strict_types=1);

use App\Adapter\Http\Middleware\Web\LocalHorizonAdmission;

return [
    'middleware'   => [LocalHorizonAdmission::class, 'web'],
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
