<?php

declare(strict_types=1);

namespace App\Application\AccessControl\Admission\RefreshSession;

use Closure;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionAdministrationAuthorization;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\User\UserId;

/**
 * Binds the package's actor/owner check to one synchronous call of the configured operation.
 */
final class SessionOperationAuthorization implements SessionAdministrationAuthorization
{
    public const string LIST = 'admin-sessions.list-authorization';
    public const string REVOKE = 'admin-sessions.revoke-authorization';

    /** @var array{UserId, UserId}|null */
    private ?array $active = null;

    /**
     * @param  Closure(): Result  $dispatch
     *
     * @return Result
     *
     * @template Result
     */
    public function run(UserId $actor, UserId $target, Closure $dispatch): mixed
    {
        $previous = $this->active;
        $this->active = [$actor, $target];
        try {
            return $dispatch();
        } finally {
            $this->active = $previous;
        }
    }

    public function assertCanManageSessions(UserId $actorId, UserId $userId): void
    {
        if ($this->active === null || ! $actorId->equals($this->active[0]) || ! $userId->equals($this->active[1])) {
            throw new SessionAdministrationAuthorizationException('Session administration is not authorized.');
        }
        // A later handler or event subscriber cannot reuse the admitted call.
        $this->active = null;
    }
}
