<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\SessionOperationAuthorization;
use Closure;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;

/**
 * Trusted caller fixture: admit the exact operation, then call its configured bus.
 */
final readonly class TrustedAdminSessionCalls
{
    /** @param (Closure(): void)|null $configure */
    public function __construct(
        private AdminSessionAdmission $admission,
        private SessionOperationAuthorization $listAuthorization,
        private SessionOperationAuthorization $revokeAuthorization,
        public QueryBus $queries,
        public CommandBus $commands,
        private ?Closure $configure = null
    ) {
    }

    /** @return ResultSet<SessionView> */
    public function list(UserId $target, Pagination $page): ResultSet
    {
        $this->configure?->__invoke();
        ['actor' => $actor, 'currentSession' => $currentSession] = $this->admission->admit(ListActiveSessions::class, $target);
        $query = new ListActiveSessions($actor, $target, $currentSession, $page);
        /** @var ResultSet<SessionView> $result */
        $result = $this->listAuthorization->run($actor, $target, fn () => $this->queries->fetch($query));

        return $result;
    }

    public function revoke(UserId $target, RefreshSessionId $session, SessionRevocationReason $reason): void
    {
        $this->configure?->__invoke();
        ['actor' => $actor, 'currentSession' => $currentSession] = $this->admission->admit(RevokeSession::class, $target);
        $this->admission->assertSessionOwner($target, $session);
        $command = new RevokeSession($actor, $currentSession, $session, $reason);
        $this->revokeAuthorization->run($actor, $target, fn () => $this->commands->execute($command));
    }
}
