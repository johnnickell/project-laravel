<?php

declare(strict_types=1);

namespace App\Application\AccessControl\Admission\RefreshSession;

use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionAdministrationAuthorization;
use Fight\AccessControl\Domain\AccessControl\User\UserId;

/**
 * Implements the package handler check without rerunning entry admission or the route-owner check.
 */
final readonly class SessionOperationAuthorization implements SessionAdministrationAuthorization
{
    public function __construct(private AdmittedSessionOperation $admitted, private string $operation)
    {
    }

    public function assertCanManageSessions(UserId $actorId, UserId $userId): void
    {
        $this->admitted->assertAllowed($this->operation, $actorId);
    }
}
