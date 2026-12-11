<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl;

use App\Application\AccessControl\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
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
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** @internal The actual authorization port stays with the operation that creates it. */
final readonly class AdminSessionDispatch implements SessionAdministrationAuthorization
{
    private function __construct(private UserId $actor, private UserId $target)
    {
    }

    /** @return ResultSet<SessionView> */
    public static function list(
        AdminSessionAdmission $admission,
        RefreshSessionRepository $sessions,
        Clock $clock,
        UserId $target,
        Pagination $page,
        ?SecurityContext $admitted
    ): ResultSet {
        if ($admitted === null) {
            $identity = $admission->admit(ListActiveSessions::class, $target);
        } else {
            $identity = $admission->admitTarget(ListActiveSessions::class, $target, $admitted);
        }
        ['actor' => $actor, 'currentSession' => $currentSession] = $identity;
        $handler = new ListActiveSessionsHandler($sessions, $clock, new self($actor, $target));

        return $handler->handle(QueryMessage::create(new ListActiveSessions($actor, $target, $currentSession, $page)));
    }

    public static function revoke(
        AdminSessionAdmission $admission,
        RefreshSessionRepository $sessions,
        Clock $clock,
        TransactionalUnitOfWork $transaction,
        EventDispatcher $events,
        AuditEvidenceRepository $audit,
        UserId $target,
        RefreshSessionId $session,
        #[SensitiveParameter] SessionRevocationReason $reason,
        ?SecurityContext $admitted
    ): void {
        if ($admitted === null) {
            $identity = $admission->admit(RevokeSession::class, $target);
        } else {
            $identity = $admission->admitTarget(RevokeSession::class, $target, $admitted);
        }
        ['actor' => $actor, 'currentSession' => $currentSession] = $identity;
        $outcome = new RevocationEvents();
        $handler = new RevokeSessionHandler(
            new AdminRevocationSessions($sessions, $actor),
            $clock,
            new self($actor, $target),
            $transaction,
            $outcome,
            $audit
        );
        try {
            $handler->handle(CommandMessage::create(new RevokeSession($actor, $currentSession, $session, $reason)));
        } catch (ResourceNotFound | RuleViolation | PermissionDenied) {
            throw new RevocationTargetRejected('Session administration rejected.');
        }

        try {
            $events->trigger($outcome->revoked());
        } catch (Throwable $failure) {
            throw new RuntimeException('Session revocation event delivery failed.', previous: $failure);
        }
    }

    public function assertCanManageSessions(UserId $actorId, UserId $userId): void
    {
        if (! $actorId->equals($this->actor) || ! $userId->equals($this->target)) {
            throw new SessionAdministrationAuthorizationException('Session administration rejected.');
        }
    }
}
