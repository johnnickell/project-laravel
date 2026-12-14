<?php

declare(strict_types=1);

use App\Adapter\Http\Action\Api\V1\Auth\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\V1\Auth\CsrfBootstrapAction;
use App\Adapter\Http\Action\Api\V1\Auth\LoginAction;
use App\Adapter\Http\Action\Api\V1\Auth\LogoutAction;
use App\Adapter\Http\Action\Api\V1\Auth\RefreshAction;
use App\Adapter\Http\Action\Api\V1\Me\CurrentPrincipalAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\ListAdminSessionsAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\RevokeAdminSessionAction;
use App\Adapter\Http\Action\Api\V1\Validations\AccountFormAction;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Authentication\Api\V1\BearerAuthentication;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Fight\AccessControl\Adapter\Middleware\Laravel\PermissionMiddleware;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\AdmissionMode;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\PermissionDeclaration;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\RequestAuthority;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

$list = Route::get('/v1/users/{userId}/sessions', [ListAdminSessionsAction::class, 'handle'])
    ->name('api.v1.admin-sessions.list');
$revoke = Route::delete('/v1/users/{userId}/sessions/{sessionId}', [RevokeAdminSessionAction::class, 'handle'])
    ->name('api.v1.admin-sessions.revoke');

app()->instance(AdminSessionRequestAdmission::class, new AdminSessionRequestAdmission(
    app(Router::class),
    $list,
    $revoke,
    static function (Request $request): RequestAuthority {
        $authentication = app()->makeWith(BearerAuthentication::class, ['request' => $request]);

        return app()->makeWith(AdminSessionAdmission::class, ['authentication' => $authentication])->authority();
    }
));

$accountOperations = [
    ['GET', '/v1/auth/csrf', CsrfBootstrapAction::class, 'csrf'],
    ['GET', '/v1/validations/{form}', AccountFormAction::class, 'form'],
    ['POST', '/v1/auth/activate', ActivateInvitationAction::class, 'activate'],
    ['POST', '/v1/auth/login', LoginAction::class, 'login'],
    ['POST', '/v1/auth/refresh', RefreshAction::class, 'refresh'],
    ['POST', '/v1/auth/logout', LogoutAction::class, 'logout'],
    ['GET', '/v1/me', CurrentPrincipalAction::class, 'me']
];
$accountRoutes = [];
foreach ($accountOperations as [$method, $path, $action, $name]) {
    $route = Route::match([$method], $path, [$action, 'handle'])
        ->middleware(PermissionMiddleware::class)->name('api.v1.account.'.$name);
    // PUBLIC here skips bearer selection; cookie POSTs independently require admitted browser proof.
    $accountRoutes[] = [$route, new PermissionDeclaration($name === 'me' ? AdmissionMode::AUTHENTICATED : AdmissionMode::PUBLIC)];
}
app()->instance(PermissionMiddleware::class, new PermissionMiddleware(
    app(Router::class),
    $accountRoutes,
    static function (Request $request): RequestAuthority {
        app(AccountTransport::class)->assertRead($request);
        $authentication = app()->makeWith(BearerAuthentication::class, ['request' => $request]);

        return app()->makeWith(AdminSessionAdmission::class, ['authentication' => $authentication])->authority();
    }
));
