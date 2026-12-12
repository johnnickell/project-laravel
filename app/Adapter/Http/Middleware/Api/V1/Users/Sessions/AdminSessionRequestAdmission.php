<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Api\V1\Users\Sessions;

use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Closure;
use Fight\AccessControl\Adapter\Middleware\Laravel\PermissionMiddleware;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\RequestAuthority;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use WeakMap;

/**
 * Binds the package's admission to one dispatch of the matched HTTP operation.
 */
final readonly class AdminSessionRequestAdmission
{
    private PermissionMiddleware $permissions;
    /** @var array<class-string, Route> */
    private array $routes;
    /** @var WeakMap<Request, array{route: Route, user: mixed, session: mixed, context: SecurityContext}> */
    private WeakMap $active;

    /** @param Closure(Request): RequestAuthority $authority */
    public function __construct(Router $router, Route $list, Route $revoke, Closure $authority)
    {
        $this->routes = [ListActiveSessions::class => $list, RevokeSession::class => $revoke];
        $this->permissions = new PermissionMiddleware($router, [
            [$list, AdminSessionAdmission::declarationFor(ListActiveSessions::class)],
            [$revoke, AdminSessionAdmission::declarationFor(RevokeSession::class)]
        ], $authority);
        $this->active = new WeakMap();
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        return $this->permissions->handle($request, function (Request $request) use ($next): Response {
            $route = $request->route();
            $context = $request->attributes->get(SecurityContext::class);
            $request->attributes->remove(SecurityContext::class);
            // The package calls next only after admission of the selected protected route.
            assert($route instanceof Route && $context instanceof SecurityContext);

            $this->active[$request] = [
                'route'   => $route,
                'user'    => $route->originalParameter('userId'),
                'session' => $route->originalParameter('sessionId'),
                'context' => $context
            ];
            try {
                return $next($request);
            } finally {
                unset($this->active[$request]);
            }
        });
    }

    public function takeRevocation(Request $request, UserId $target, RefreshSessionId $sessionId): SecurityContext
    {
        $scope = $this->active[$request] ?? null;
        $routeUser = $scope['user'] ?? null;
        $routeSession = $scope['session'] ?? null;
        if (
            ! is_string($routeUser) || ! is_string($routeSession)
            || ! $target->equals(AdminSessionInput::user($routeUser))
            || ! $sessionId->equals(AdminSessionInput::session($routeSession))
        ) {
            throw new LogicException('The route has no matching active session admission.');
        }

        return $this->take($request, RevokeSession::class, $routeUser, $routeSession);
    }

    /** @internal Consumed by the matched action, never accepted from its callers. */
    public function take(Request $request, string $operation, string $userId, ?string $sessionId = null): SecurityContext
    {
        $scope = $this->active[$request] ?? null;
        if (
            $scope === null
            || $scope['route'] !== ($this->routes[$operation] ?? null)
            || $scope['route'] !== $request->route()
            || $scope['user'] !== $userId
            || $scope['session'] !== $sessionId
        ) {
            throw new LogicException('The route has no matching active session admission.');
        }

        unset($this->active[$request]);

        return $scope['context'];
    }
}
