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
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Validation\Data\ApplicationData;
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
        $input = $request->attributes->get(ApplicationData::class);
        if (! $input instanceof ApplicationData) {
            throw new LogicException('The route has no validated admin session input.');
        }
        $message = match ($operation) {
            'list'   => $this->list($request, $userId, $input),
            'revoke' => $this->revoke($request, $userId, $sessionId, $input),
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

    private function list(Request $request, string $userId, ApplicationData $input): ListActiveSessions
    {
        $pagination = AdminSessionInput::pagination($input);
        $context = $this->requests->take($request, ListActiveSessions::class, $userId);
        $target = AdminSessionInput::user($userId);
        ['actor' => $actor, 'currentSession' => $currentSession] = $this->admission->admitTarget(ListActiveSessions::class, $target, $context);

        return new ListActiveSessions($actor, $target, $currentSession, $pagination);
    }

    private function revoke(Request $request, string $userId, mixed $sessionId, ApplicationData $input): RevokeSession
    {
        $value = $input->get('reason');
        if (! is_string($value) || ! is_string($sessionId)) {
            throw new LogicException('The route has no validated revocation input.');
        }
        $reason = AdminSessionInput::reason($value);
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
