<?php

declare(strict_types=1);

namespace App\Application\AccessControl\Admission\RefreshSession;

use Closure;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\AdmissionMode;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\PermissionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\PermissionDeclaration;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\RequestAuthority;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\StateConflict;
use LogicException;

final class AdminSessionAdmission
{
    public const string READ = 'READ_SESSIONS';
    public const string REVOKE = 'DELETE_SESSIONS';

    private readonly AuthoritativePrincipalResolver $principals; // @phpstan-ignore property.internalClass (Documented v0.11.1 User composition.)
    private ?RevokeSession $admittedRevocation = null;

    /** @param Closure(UserId, RefreshSessionId): SecurityContext $requestAdmission */
    public function __construct(
        private readonly AuthenticationContextProvider $authentication,
        private readonly UserRepository $users,
        private readonly RefreshSessionRepository $sessions,
        RoleRepository $roles,
        private readonly PermissionRepository $permissions,
        Clock $clock,
        private readonly Closure $requestAdmission
    ) {
        $this->principals = new AuthoritativePrincipalResolver($users, $sessions, $roles, $permissions, $clock); // @phpstan-ignore method.internalClass, new.internalClass (Documented v0.11.1 User composition.)
    }

    public static function declarationFor(string $operation): ?PermissionDeclaration
    {
        $permission = match ($operation) {
            ListActiveSessions::class => self::READ,
            RevokeSession::class => self::REVOKE,
            default => null,
        };

        return $permission === null ? null : new PermissionDeclaration(AdmissionMode::PROTECTED, [PermissionName::fromString($permission)]);
    }

    /**
     * Selects fresh User authority for one invocation of the package admission gate
     */
    public function authority(): RequestAuthority
    {
        return RequestAuthority::user(new CurrentPrincipalProvider($this->authentication, $this->principals));
    }

    /** @return array{actor: UserId, currentSession: RefreshSessionId} */
    public function admit(string $operation, UserId $target): array
    {
        $declaration = self::declarationFor($operation);
        try {
            $context = new PermissionAdmission()->admit($declaration, $this->authority());
        } catch (PermissionDenied) {
            throw new PermissionDenied('Session administration rejected.');
        }

        assert($context !== null);

        return $this->admitTarget($operation, $target, $context);
    }

    /**
     * Checks the exact scope of a trusted, already admitted request without resolving grants again.
     *
     * @return array{actor: UserId, currentSession: RefreshSessionId}
     */
    public function admitTarget(string $operation, UserId $target, SecurityContext $context): array
    {
        $principal = $context->getAuthenticatedAuthority();
        $required = self::declarationFor($operation)?->requirements[0] ?? null;
        if (! $principal instanceof AuthenticatedUserPrincipal || $required === null || ! $context->hasPermission($required)) {
            throw new LogicException('A matching admitted User operation is required.');
        }
        $this->assertManagedPermission($principal, $required);

        $actor = $principal->getUserId();
        if ($target->equals($actor)) {
            throw new PermissionDenied('Session administration rejected.');
        }
        $user = $this->users->getById($target);
        if ($user === null) {
            throw new AdminSessionUserMissing('Session administration rejected.');
        }
        if (! $target->equals($user->getId())) {
            throw new LogicException('The User repository returned a different target identity.');
        }

        return ['actor' => $actor, 'currentSession' => $principal->getRefreshSessionId()];
    }

    /** @param Closure(RevokeSession): void $dispatch */
    public function withRevocation(
        UserId $target,
        RefreshSessionId $sessionId,
        SessionRevocationReason $reason,
        Closure $dispatch,
        bool $http = false
    ): void {
        $operation = RevokeSession::class;
        if ($http) {
            $context = ($this->requestAdmission)($target, $sessionId);
            $identity = $this->admitTarget($operation, $target, $context);
        } else {
            $identity = $this->admit($operation, $target);
        }
        $this->assertSessionOwner($target, $sessionId);
        $command = new RevokeSession($identity['actor'], $identity['currentSession'], $sessionId, $reason);
        $previous = $this->admittedRevocation;
        $this->admittedRevocation = $command;
        try {
            $dispatch($command);
        } finally {
            $this->admittedRevocation = $previous;
        }
    }

    public function consumeRevocation(RevokeSession $command): void
    {
        if ($this->admittedRevocation !== $command) {
            throw new PermissionDenied('Session administration rejected.');
        }
        $this->admittedRevocation = null;
    }

    private function assertSessionOwner(UserId $target, RefreshSessionId $sessionId): void
    {
        $session = $this->sessions->getById($sessionId);
        if ($session === null || ! $session->getId()->equals($sessionId) || ! $session->getUserId()->equals($target)) {
            throw new StateConflict();
        }
    }

    private function assertManagedPermission(AuthenticatedUserPrincipal $principal, PermissionName $required): void
    {
        // The package's admitted snapshot retains identity and name, but does not carry the definition tier.
        $definition = $this->permissions->getByName($required);
        if (
            $definition === null
            || ! $definition->isManaged()
            || $definition->getTier() !== PermissionTier::SUPER_ADMIN_ONLY
            || ! $definition->getName()->equals($required)
            || ! array_any(
                $principal->getPermissions(),
                static fn (PrincipalPermission $permission): bool => $permission->getName()->equals($required)
                    && $permission->getPermissionId()->equals($definition->getId())
            )
        ) {
            throw new LogicException('The managed session permission definition is inconsistent.');
        }
    }
}
