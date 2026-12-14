<?php

declare(strict_types=1);

use App\Adapter\Http\Middleware\Api\V1\ApiTransport;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\ValidateAdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use Fight\AccessControl\Adapter\Middleware\Laravel\PermissionMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up'
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(ApiTransport::class);
        $middleware->remove(HandleCors::class);
        $middleware->trimStrings(except: [static fn (Request $request): bool => $request->is('api/v1/*')]);
        $middleware->convertEmptyStringsToNull(except: [static fn (Request $request): bool => $request->is('api/v1/*')]);
        $middleware->prependToPriorityList(SubstituteBindings::class, PermissionMiddleware::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, AdminSessionRequestAdmission::class);
        $middleware->appendToPriorityList(SubstituteBindings::class, ValidateInput::class);
        $middleware->appendToPriorityList(ValidateInput::class, ValidateAdminSessionInput::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );
    })->create();

// Artisan --env is resolved by Laravel; a config cache can mask an explicit APP_ENV.
$app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
    if ($app->environment('testing') || env('APP_ENV') === 'testing') {
        $app['env'] = 'testing';
        $app['config']->set('app.env', 'testing');
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections', [
            'sqlite' => array_replace($app['config']->get('database.connections.sqlite'), [
                'url'      => null,
                'database' => ':memory:'
            ])
        ]);
    }
});

return $app;
