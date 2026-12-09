<?php

declare(strict_types=1);

namespace App\Application\AccessControl;

use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionAdministrationAuthorization;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use LogicException;

/** @internal One admitted invocation; never a container binding or reusable grant. */
final readonly class AdminSessionScope implements SessionAdministrationAuthorization
{
    public function __construct(
        private string $operation,
        public UserId $actor,
        public RefreshSessionId $currentSession,
        public UserId $target,
    ) {}

    public function authorizationFor(string $operation): SessionAdministrationAuthorization
    {
        if ($this->operation !== $operation) {
            throw new LogicException('The session operation does not match its admission.');
        }

        return $this;
    }

    public function assertCanManageSessions(UserId $actorId, UserId $userId): void
    {
        if (! $actorId->equals($this->actor) || ! $userId->equals($this->target)) {
            throw new SessionAdministrationAuthorizationException('Session administration rejected.');
        }
    }
}
