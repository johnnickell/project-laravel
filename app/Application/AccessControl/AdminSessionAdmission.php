<?php

declare(strict_types=1);

namespace App\Application\AccessControl;

use Fight\AccessControl\Application\AccessControl\Authorization\Admission\AdmissionMode;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\PermissionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\PermissionDeclaration;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\RequestAuthority;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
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
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use LogicException;

final readonly class AdminSessionAdmission
{
    private AuthoritativePrincipalResolver $principals; // @phpstan-ignore property.internalClass (Documented v0.11.1 User composition.)

    public function __construct(
        private AuthenticationContextProvider $authentication,
        private UserRepository $users,
        RefreshSessionRepository $sessions,
        RoleRepository $roles,
        private PermissionRepository $permissions,
        Clock $clock,
    ) {
        $this->principals = new AuthoritativePrincipalResolver($users, $sessions, $roles, $permissions, $clock); // @phpstan-ignore method.internalClass, new.internalClass (Documented v0.11.1 User composition.)
    }

    public static function declarationFor(string $operation): ?PermissionDeclaration
    {
        $permission = match ($operation) {
            ListActiveSessions::class => 'READ_SESSIONS',
            RevokeSession::class => 'DELETE_SESSIONS',
            default => null,
        };

        return $permission === null ? null : new PermissionDeclaration(AdmissionMode::PROTECTED, [PermissionName::fromString($permission)]);
    }

    /** @return array{actor: UserId, currentSession: RefreshSessionId} */
    public function admit(string $operation, UserId $target): array
    {
        $declaration = self::declarationFor($operation);
        $authority = RequestAuthority::user(new CurrentPrincipalProvider($this->authentication, $this->principals));
        try {
            $context = new PermissionAdmission()->admit($declaration, $authority);
        } catch (PermissionDenied) {
            throw new PermissionDenied('Session administration rejected.');
        }

        assert($context !== null && $declaration !== null);
        $principal = $context->getAuthenticatedAuthority();
        assert($principal instanceof AuthenticatedUserPrincipal);
        $this->assertManagedPermission($principal, $declaration->requirements[0]);

        $actor = $principal->getUserId();
        if ($target->equals($actor)) {
            throw new PermissionDenied('Session administration rejected.');
        }
        $user = $this->users->getById($target);
        if ($user === null) {
            throw new PermissionDenied('Session administration rejected.');
        }
        if (! $target->equals($user->getId())) {
            throw new LogicException('The User repository returned a different target identity.');
        }

        return ['actor' => $actor, 'currentSession' => $principal->getRefreshSessionId()];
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
                    && $permission->getPermissionId()->equals($definition->getId()),
            )
        ) {
            throw new LogicException('The managed session permission definition is inconsistent.');
        }
    }
}
