<?php

declare(strict_types=1);

use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpFoundation\Response;

// The shell does not use Laravel's web session or issue framework cookies.
$stateless = [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class];
Route::view('/', 'home')->withoutMiddleware($stateless)->name('home');
Route::get('/{page}', static function (Request $request): Response {
    if (! in_array('text/html', $request->getAcceptableContentTypes(), true) || $request->prefers(['text/html', 'application/json']) !== 'text/html') {
        abort(404);
    }

    return response()->view('home', ['workspace' => true], headers: [
        'Cache-Control'   => 'no-store',
        'Referrer-Policy' => 'no-referrer',
        'Vary'            => 'Accept'
    ]);
})->where('page', '(?!(?i:api|assets|build|storage|up|health|healthz|readyz|livez|horizon|telescope|pulse|sanctum|docs|metrics|mailpit|broadcasting|server-status)(?:/|$))[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*/?')->withoutMiddleware($stateless)->name('workspace');
