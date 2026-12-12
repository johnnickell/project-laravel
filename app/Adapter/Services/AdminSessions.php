<?php

declare(strict_types=1);

namespace App\Adapter\Services;

use App\Adapter\Events\RevocationEvents;
use App\Adapter\Exceptions\RevocationTargetRejected;
use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Adapter\Persistence\AdminRevocationSessions;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\QueryHandler\ListActiveSessionsHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionAdministrationAuthorization;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use Fight\Common\Domain\Messaging\Query\QueryMessage;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use Illuminate\Http\Request;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Runs package handlers only after fresh or serving-route admission.
 */
final readonly class AdminSessions
{
    public function __construct(
        private AdminSessionAdmission $admission,
        private RefreshSessionRepository $sessions,
        private Clock $clock,
        private TransactionalUnitOfWork $transaction,
        private EventDispatcher $events,
        private AuditEvidenceRepository $audit,
        private ?AdminSessionRequestAdmission $httpAdmission = null
    ) {
    }

    /** @return ResultSet<SessionView> */
    public function list(UserId $target, Pagination $page): ResultSet
    {
        return $this->dispatchList($target, $page, $this->admission->admit(ListActiveSessions::class, $target));
    }

    /** @return ResultSet<SessionView> */
    public function listForRequest(Request $request, string $userId, Pagination $page): ResultSet
    {
        $context = $this->httpAdmission()->take($request, ListActiveSessions::class, $userId);
        $target = AdminSessionInput::user($userId);

        return $this->dispatchList($target, $page, $this->admission->admitTarget(ListActiveSessions::class, $target, $context));
    }

    public function revoke(UserId $target, RefreshSessionId $session, #[SensitiveParameter] SessionRevocationReason $reason): void
    {
        $this->dispatchRevoke($target, $session, $reason, $this->admission->admit(RevokeSession::class, $target));
    }

    public function revokeForRequest(
        Request $request,
        string $userId,
        string $sessionId,
        #[SensitiveParameter] SessionRevocationReason $reason
    ): void {
        $context = $this->httpAdmission()->take($request, RevokeSession::class, $userId, $sessionId);
        $target = AdminSessionInput::user($userId);
        $this->dispatchRevoke(
            $target,
            AdminSessionInput::session($sessionId),
            $reason,
            $this->admission->admitTarget(RevokeSession::class, $target, $context)
        );
    }

    private function httpAdmission(): AdminSessionRequestAdmission
    {
        return $this->httpAdmission ?? throw new LogicException('HTTP session admission is not configured.');
    }

    /**
     * @param  array{actor: UserId, currentSession: RefreshSessionId}  $identity
     *
     * @return ResultSet<SessionView>
     */
    private function dispatchList(UserId $target, Pagination $page, array $identity): ResultSet
    {
        ['actor' => $actor, 'currentSession' => $currentSession] = $identity;
        $handler = new ListActiveSessionsHandler($this->sessions, $this->clock, $this->authorization($actor, $target));

        return $handler->handle(QueryMessage::create(new ListActiveSessions($actor, $target, $currentSession, $page)));
    }

    /** @param array{actor: UserId, currentSession: RefreshSessionId} $identity */
    private function dispatchRevoke(
        UserId $target,
        RefreshSessionId $session,
        #[SensitiveParameter] SessionRevocationReason $reason,
        array $identity
    ): void {
        ['actor' => $actor, 'currentSession' => $currentSession] = $identity;
        $outcome = new RevocationEvents();
        $handler = new RevokeSessionHandler(
            new AdminRevocationSessions($this->sessions, $actor),
            $this->clock,
            $this->authorization($actor, $target),
            $this->transaction,
            $outcome,
            $this->audit
        );
        try {
            $handler->handle(CommandMessage::create(new RevokeSession($actor, $currentSession, $session, $reason)));
        } catch (ResourceNotFound | RuleViolation | PermissionDenied) {
            throw new RevocationTargetRejected('Session administration rejected.');
        }

        try {
            $this->events->trigger($outcome->revoked());
        } catch (Throwable $failure) {
            throw new RuntimeException('Session revocation event delivery failed.', previous: $failure);
        }
    }

    private function authorization(UserId $actor, UserId $target): SessionAdministrationAuthorization
    {
        return new readonly class ($actor, $target) implements SessionAdministrationAuthorization
        {
            public function __construct(private UserId $actor, private UserId $target)
            {
            }

            public function assertCanManageSessions(UserId $actorId, UserId $userId): void
            {
                if (! $actorId->equals($this->actor) || ! $userId->equals($this->target)) {
                    throw new SessionAdministrationAuthorizationException('Session administration rejected.');
                }
            }
        };
    }
}
