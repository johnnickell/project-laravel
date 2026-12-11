<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up'
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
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
