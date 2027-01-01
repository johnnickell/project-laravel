<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Api\V1;

use App\Adapter\Http\Responder\Api\V1\Auth\AccountResponseHeaders;
use Closure;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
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
        if (! $request->is('api', 'api/*')) {
            return $next($request);
        }

        $accountWire = $request->is('api/v1/me', 'api/v1/auth', 'api/v1/auth/*', 'api/v1/validations', 'api/v1/validations/*');
        $correlation = Str::uuid()->toString();
        if ($accountWire) {
            $correlation = str_replace('-', '', $correlation);
        }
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
            try {
                $response = $next($request);
            } finally {
                // The package publishes its admitted identity as a request attribute.
                $request->attributes->remove(SecurityContext::class);
            }
        }

        $response->headers->set('X-Correlation-ID', $correlation);
        if ($accountWire) {
            return new Response(
                (string) $response->getContent(),
                $response->getStatusCode(),
                AccountResponseHeaders::from($response->headers)
            )->setProtocolVersion($response->getProtocolVersion());
        }
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
