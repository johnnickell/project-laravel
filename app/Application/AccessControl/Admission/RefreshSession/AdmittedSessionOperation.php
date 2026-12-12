<?php

declare(strict_types=1);

namespace App\Application\AccessControl\Admission\RefreshSession;

use Closure;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\User\UserId;

/**
 * Carries the admitted actor and operation across one synchronous bus call.
 */
final class AdmittedSessionOperation
{
    /** @var array{operation: string, actor: UserId}|null */
    private ?array $active = null;

    /**
     * @param  Closure(): Result  $dispatch
     *
     * @return Result
     *
     * @template Result
     */
    public function run(string $operation, UserId $actor, Closure $dispatch): mixed
    {
        $previous = $this->active;
        $this->active = ['operation' => $operation, 'actor' => $actor];
        try {
            return $dispatch();
        } finally {
            $this->active = $previous;
        }
    }

    public function assertAllowed(string $operation, UserId $actor): void
    {
        if ($this->active === null || $operation !== $this->active['operation'] || ! $actor->equals($this->active['actor'])) {
            throw new SessionAdministrationAuthorizationException('Session administration is not authorized.');
        }
        // Do not let an event subscriber reuse the consumed admission.
        $this->active = null;
    }
}
