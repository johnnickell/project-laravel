<?php

declare(strict_types=1);

use App\Adapter\Http\Action\Api\V1\Users\Sessions\ListAdminSessionsAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\RevokeAdminSessionAction;
use App\Adapter\Http\Authentication\Api\V1\BearerAuthentication;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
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
