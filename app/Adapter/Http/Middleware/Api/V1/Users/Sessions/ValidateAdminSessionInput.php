<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Api\V1\Users\Sessions;

use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionUserMissing;
use App\Application\AccessControl\Admission\RefreshSession\AdmittedSessionOperation;
use Closure;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\Common\Application\Error\Exception\StateConflict;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Maps admitted route input to the package message before invoking the action.
 */
final readonly class ValidateAdminSessionInput
{
    public function __construct(
        private AdminSessionRequestAdmission $requests,
        private AdminSessionAdmission $admission,
        private AdmittedSessionOperation $admitted
    ) {
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $operation): Response
    {
        $userId = $request->route('userId');
        $sessionId = $request->route('sessionId');
        if (! is_string($userId)) {
            throw new LogicException('A user route parameter is required.');
        }
        $message = match ($operation) {
            'list' => $this->list($request, $userId),
            'revoke' => $this->revoke($request, $userId, $sessionId),
            default => throw new LogicException('Unknown admin session input declaration.'),
        };
        $key = $message::class;
        $request->attributes->set($key, $message);
        try {
            return $this->admitted->run($key, $message->getActorId(), static fn (): Response => $next($request));
        } finally {
            $request->attributes->remove($key);
        }
    }

    private function list(Request $request, string $userId): ListActiveSessions
    {
        $pagination = AdminSessionInput::pagination($request);
        $context = $this->requests->take($request, ListActiveSessions::class, $userId);
        $target = AdminSessionInput::user($userId);
        ['actor' => $actor, 'currentSession' => $currentSession] = $this->admission->admitTarget(ListActiveSessions::class, $target, $context);

        return new ListActiveSessions($actor, $target, $currentSession, $pagination);
    }

    private function revoke(Request $request, string $userId, mixed $sessionId): RevokeSession
    {
        $reason = $request->attributes->get(SessionRevocationReason::class);
        if (! $reason instanceof SessionRevocationReason || ! is_string($sessionId)) {
            throw new LogicException('The route has no validated revocation input.');
        }
        $target = AdminSessionInput::user($userId);
        $session = AdminSessionInput::session($sessionId);
        $context = $this->requests->take($request, RevokeSession::class, $userId, $sessionId);
        try {
            return $this->admission->admitRevocation($target, $session, $reason, $context);
        } catch (AdminSessionUserMissing) {
            throw new StateConflict();
        }
    }
}
