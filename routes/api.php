<?php

declare(strict_types=1);

use App\Adapter\AccessControl\Http\AdminSessionRequestAdmission;
use App\Adapter\AccessControl\Http\BearerAuthentication;
use App\Adapter\AccessControl\Http\ListAdminSessionsAction;
use App\Adapter\AccessControl\Http\RevokeAdminSessionAction;
use App\Application\AccessControl\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\RequestAuthority;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

$list = Route::get('/v1/users/{userId}/sessions', [ListAdminSessionsAction::class, 'handle'])
    ->middleware(AdminSessionRequestAdmission::class)->name('api.v1.admin-sessions.list');
$revoke = Route::delete('/v1/users/{userId}/sessions/{sessionId}', [RevokeAdminSessionAction::class, 'handle'])
    ->middleware(AdminSessionRequestAdmission::class)->name('api.v1.admin-sessions.revoke');

app()->instance(AdminSessionRequestAdmission::class, new AdminSessionRequestAdmission(
    app(Router::class),
    $list,
    $revoke,
    static function (Request $request): RequestAuthority {
        $authentication = app()->makeWith(BearerAuthentication::class, ['request' => $request]);

        return app()->makeWith(AdminSessionAdmission::class, ['authentication' => $authentication])->authority();
    }
));
