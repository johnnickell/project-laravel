<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl;

use App\Application\AccessControl\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\QueryHandler\ListActiveSessionsHandler;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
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

/** Trusted in-process entry. The composed authentication provider, not the call payload, supplies identity. */
final readonly class AdminSessions
{
    public function __construct(
        private AdminSessionAdmission $admission,
        private RefreshSessionRepository $sessions,
        private Clock $clock,
        private TransactionalUnitOfWork $transaction,
        private EventDispatcher $events,
    ) {}

    /** @return ResultSet<SessionView> */
    public function list(UserId $target, Pagination $page): ResultSet
    {
        $scope = $this->admission->admit(ListActiveSessions::class, $target);
        $handler = new ListActiveSessionsHandler($this->sessions, $this->clock, $scope->authorizationFor(ListActiveSessions::class));

        return $handler->handle(QueryMessage::create(new ListActiveSessions($scope->actor, $scope->target, $scope->currentSession, $page)));
    }

    public function revoke(UserId $target, RefreshSessionId $session, #[SensitiveParameter] SessionRevocationReason $reason): void
    {
        $scope = $this->admission->admit(RevokeSession::class, $target);
        $outcome = new RevocationEvents;
        $handler = new RevokeSessionHandler(
            new AdminRevocationSessions($this->sessions, $scope->actor),
            $this->clock,
            $scope->authorizationFor(RevokeSession::class),
            $this->transaction,
            $outcome,
        );
        try {
            $handler->handle(CommandMessage::create(new RevokeSession($scope->actor, $scope->currentSession, $session, $reason)));
        } catch (ResourceNotFound|RuleViolation|PermissionDenied) {
            throw new PermissionDenied('Session administration rejected.');
        }

        try {
            $this->events->trigger($outcome->revoked());
        } catch (Throwable $failure) {
            throw new RuntimeException('Session revocation event delivery failed.', previous: $failure);
        }
    }
}
