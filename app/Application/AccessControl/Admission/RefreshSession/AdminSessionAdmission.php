<?php

declare(strict_types=1);

namespace App\Application\AccessControl\Admission\RefreshSession;

use Fight\AccessControl\Application\AccessControl\Authorization\Admission\AdmissionMode;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\PermissionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\PermissionDeclaration;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\RequestAuthority;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\StateConflict;
use LogicException;

final readonly class AdminSessionAdmission
{
    public const string READ = 'READ_SESSIONS';
    public const string REVOKE = 'DELETE_SESSIONS';

    public function __construct(
        private AuthenticationContextProvider $authentication,
        private AuthoritativePrincipalResolver $principalResolver,
        private UserRepository $users,
        private RefreshSessionRepository $sessions,
        private PermissionRepository $permissions
    ) {
    }

    /**
     * Selects fresh User authority for one invocation of the package admission gate
     */
    public function authority(): RequestAuthority
    {
        return RequestAuthority::user(new CurrentPrincipalProvider($this->authentication, $this->principalResolver));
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

        assert($declaration !== null && $context !== null);

        return $this->admitTarget($declaration->getRequirements()[0], $target, $context);
    }

    /**
     * Checks the exact scope of a trusted, already admitted request without resolving grants again.
     *
     * @return array{actor: UserId, currentSession: RefreshSessionId}
     */
    public function admitTarget(PermissionName $required, UserId $target, SecurityContext $context): array
    {
        $principal = $context->getAuthenticatedAuthority();
        // The package's admitted snapshot retains identity and name, but does not carry the definition tier.
        if (
            ! $principal instanceof AuthenticatedUserPrincipal
            || ($definition = $this->permissions->getByName($required)) === null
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

    public function assertSessionOwner(UserId $target, RefreshSessionId $sessionId): void
    {
        // The package revocation handler skips its administrative port for self-service.
        $session = $this->sessions->getById($sessionId);
        if ($session === null || ! $session->getId()->equals($sessionId) || ! $session->getUserId()->equals($target)) {
            throw new StateConflict();
        }
    }

    private static function declarationFor(string $operation): ?PermissionDeclaration
    {
        $permission = match ($operation) {
            ListActiveSessions::class => self::READ,
            RevokeSession::class => self::REVOKE,
            default => null,
        };

        return $permission === null ? null : new PermissionDeclaration(AdmissionMode::PROTECTED, [PermissionName::fromString($permission)]);
    }
}
