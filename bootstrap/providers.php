<?php

declare(strict_types=1);

use App\Adapter\Providers\AccountServiceProvider;
use App\Adapter\Providers\FightServiceProvider;
use App\Adapter\Providers\FirstAdminServiceProvider;

return [
    FightServiceProvider::class,
    FirstAdminServiceProvider::class,
    AccountServiceProvider::class
];
