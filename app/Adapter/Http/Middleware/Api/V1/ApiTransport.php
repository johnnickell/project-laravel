<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Api\V1;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Selects the JSON-only, same-origin API transport without affecting the HTML pipeline
 */
final readonly class ApiTransport
{
    public const string CORRELATION = 'fight.api.correlation';

    public function __construct(private Repository $config, private ExceptionHandler $errors)
    {
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1/*')) {
            return $next($request);
        }

        $correlation = Str::uuid()->toString();
        $request->attributes->set(self::CORRELATION, $correlation);
        $request->headers->set('Accept', 'application/json');
        $origin = $request->headers->all('Origin');
        $site = $request->headers->all('Sec-Fetch-Site');
        $expected = rtrim((string) $this->config->get('app.url'), '/');
        if (
            ($origin !== [] && (! str_starts_with($expected, 'https://') || $origin !== [$expected]))
            || ($site !== [] && $site !== ['same-origin'] && $site !== ['none'])
        ) {
            $response = $this->errors->render($request, new AccessDeniedHttpException());
        } elseif ($request->getRealMethod() !== $request->getMethod()) {
            $response = $this->errors->render($request, new BadRequestHttpException());
        } else {
            $response = $next($request);
        }

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Correlation-ID', $correlation);

        return $response;
    }
}
