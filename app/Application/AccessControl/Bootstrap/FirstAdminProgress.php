<?php

declare(strict_types=1);

namespace App\Application\AccessControl\Bootstrap;

use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPermissionDefinition;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyChangeAction;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyPlan;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedRoleDefinition;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Query\PreviewManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Messaging\Query\QueryBus;
use LogicException;
use Throwable;

/**
 * Inspects managed policy and persisted progress for a first-admin reservation.
 */
final readonly class FirstAdminProgress
{
    public const string ROLE_ID = '16aef4ef-f7d7-4a5b-8b7f-b9194c619e3e';

    private const string MEMBER_ROLE_ID = '01a132ed-a1d6-4d5a-ba84-55c8cafc8f43';

    public function __construct(private QueryBus $queryBus, private UserRepository $users)
    {
    }

    public static function policy(RoleId $role): ManagedPolicy
    {
        $read = PermissionId::fromString('00a3052b-6006-41e2-9a72-69d73d21e86f');
        $revoke = PermissionId::fromString('dd7bf32a-0a4a-4e74-8b8c-fd2fdee9c667');

        return new ManagedPolicy(
            [
                new ManagedPermissionDefinition($read, PermissionName::fromString(AdminSessionAdmission::READ), PermissionTier::SUPER_ADMIN_ONLY),
                new ManagedPermissionDefinition($revoke, PermissionName::fromString(AdminSessionAdmission::REVOKE), PermissionTier::SUPER_ADMIN_ONLY)
            ],
            [
                new ManagedRoleDefinition(RoleId::fromString(self::MEMBER_ROLE_ID), RoleName::fromString('ROLE_USER'), []),
                new ManagedRoleDefinition($role, RoleName::fromString(Role::SUPER_ADMIN_NAME), [$read, $revoke])
            ],
            [$read, $revoke]
        );
    }

    /** @phpstan-impure Rechecks persisted assignments after independently committed commands. */
    public function administratorAssigned(RoleId $role): bool
    {
        return $this->users->hasRoleAssignment($role);
    }

    /** @phpstan-impure Reads the candidate again after the invitation command. */
    public function candidate(UserId $id): ?User
    {
        return $this->users->getById($id);
    }

    /**
     * Returns only inspected state, never private diagnostics or a delivery promise.
     */
    public function inspect(UserId $id, RoleId $role): string
    {
        try {
            if (! $this->invited($id)) {
                return 'invitation_not_observed';
            }

            return $this->users->getById($id)?->hasRole($role) === true ? 'committed' : 'invitation_only';
        } catch (Throwable) {
            return 'uncertain';
        }
    }

    public function invited(UserId $id): bool
    {
        $status = $this->queryBus->fetch(new FindInvitationDeliveryStatus($id));

        return $status instanceof InvitationDeliveryStatusView && $status->getUserId()->equals($id)
            && $status->getOrigin() === ActivationOrigin::PRIVATE_INVITATION;
    }

    /** @param list<ManagedPolicyChangeAction> $allowed */
    public function assertPolicy(ManagedPolicy $policy, array $allowed): void
    {
        $plan = $this->queryBus->fetch(new PreviewManagedPolicy($policy));
        if (
            ! $plan instanceof ManagedPolicyPlan
            || count($plan->getRoles()) !== count($policy->getRoles())
            || count($plan->getPermissions()) !== count($policy->getPermissions())
        ) {
            throw new LogicException('Bootstrap policy could not be verified.');
        }
        foreach ([...$plan->getRoles(), ...$plan->getPermissions()] as $item) {
            if (! in_array($item->getAction(), $allowed, true)) {
                throw new LogicException('Installed policy differs from the bootstrap policy.');
            }
        }
    }
}
