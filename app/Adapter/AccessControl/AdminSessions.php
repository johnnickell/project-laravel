<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl;

use App\Application\AccessControl\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use SensitiveParameter;

/**
 * Shared package entry. Only the serving HTTP adapter uses the already-admitted methods.
 */
final readonly class AdminSessions
{
    public function __construct(
        private AdminSessionAdmission $admission,
        private RefreshSessionRepository $sessions,
        private Clock $clock,
        private TransactionalUnitOfWork $transaction,
        private EventDispatcher $events,
        private AuditEvidenceRepository $audit
    ) {
    }

    /** @return ResultSet<SessionView> */
    public function list(UserId $target, Pagination $page): ResultSet
    {
        return AdminSessionDispatch::list($this->admission, $this->sessions, $this->clock, $target, $page, null);
    }

    /**
     * Continues this HTTP call with the snapshot from the serving Permission middleware
     *
     * @return ResultSet<SessionView>
     */
    public function listAdmitted(UserId $target, Pagination $page, SecurityContext $admitted): ResultSet
    {
        return AdminSessionDispatch::list($this->admission, $this->sessions, $this->clock, $target, $page, $admitted);
    }

    public function revoke(UserId $target, RefreshSessionId $session, #[SensitiveParameter] SessionRevocationReason $reason): void
    {
        $this->dispatchRevoke($target, $session, $reason, null);
    }

    /**
     * Continues this HTTP call with the snapshot from the serving Permission middleware
     */
    public function revokeAdmitted(
        UserId $target,
        RefreshSessionId $session,
        #[SensitiveParameter] SessionRevocationReason $reason,
        SecurityContext $admitted
    ): void {
        $this->dispatchRevoke($target, $session, $reason, $admitted);
    }

    private function dispatchRevoke(
        UserId $target,
        RefreshSessionId $session,
        #[SensitiveParameter] SessionRevocationReason $reason,
        ?SecurityContext $admitted
    ): void {
        AdminSessionDispatch::revoke(
            $this->admission,
            $this->sessions,
            $this->clock,
            $this->transaction,
            $this->events,
            $this->audit,
            $target,
            $session,
            $reason,
            $admitted
        );
    }
}
