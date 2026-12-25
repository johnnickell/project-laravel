<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Web;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class LocalHorizonAdmission
{
    public function __construct(private Application $app)
    {
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // Only the dedicated private tool backend sets this FastCGI parameter, never an HTTP header.
        if (! $this->app->environment('local') || $request->server('FIGHT_HORIZON') !== '1' || ! $request->isSecure()) {
            throw new AccessDeniedHttpException();
        }

        return $next($request);
    }
}
