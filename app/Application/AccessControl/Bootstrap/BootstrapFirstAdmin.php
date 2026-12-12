<?php

declare(strict_types=1);

namespace App\Application\AccessControl\Bootstrap;

use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Command\ReconcileManagedPolicy;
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
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use Throwable;

/**
 * Coordinates independent package transactions for an already admitted reservation.
 */
final readonly class BootstrapFirstAdmin
{
    public const string ROLE_ID = '16aef4ef-f7d7-4a5b-8b7f-b9194c619e3e';

    public function __construct(private CommandBus $commands, private QueryBus $queries, private UserRepository $users)
    {
    }

    /**
     * Returns only inspected state, never private diagnostics or a delivery promise.
     */
    public function complete(UserId $id, EmailAddress $email): string
    {
        $role = RoleId::fromString(self::ROLE_ID);
        $actor = SystemId::generate();
        try {
            if ($this->users->hasRoleAssignment($role)) {
                return $this->users->getById($id)?->hasRole($role) === true && $this->invited($id) ? 'committed' : 'refused';
            }
            $policy = self::policy($role);
            $this->assertPolicy($policy, [ManagedPolicyChangeAction::CREATE, ManagedPolicyChangeAction::UNCHANGED]);
            $this->commands->execute(new ReconcileManagedPolicy($policy, $actor));
            $this->assertPolicy($policy, [ManagedPolicyChangeAction::UNCHANGED]);
            if ($this->users->getById($id) === null) {
                $this->commands->execute(new InvitePendingUser($actor, $id, $email));
            }
            $user = $this->users->getById($id);
            if (
                $user === null || $user->getState() !== UserState::PENDING_ACTIVATION
                || $user->getEmail()->canonical() !== $email->canonical() || ! $this->invited($id)
            ) {
                return 'refused';
            }
            if ($this->users->hasRoleAssignment($role)) {
                return $user->hasRole($role) ? 'committed' : 'refused';
            }
            $this->commands->execute(new AssignRoleToUser($actor, $id, $role));
        } catch (Throwable) {
            // Any of the package transactions may have committed before the exception.
        }
        try {
            if (! $this->invited($id)) {
                return 'invitation_not_observed';
            }

            return $this->users->getById($id)?->hasRole($role) === true ? 'committed' : 'invitation_only';
        } catch (Throwable) {
            return 'uncertain';
        }
    }

    private static function policy(RoleId $role): ManagedPolicy
    {
        $read = PermissionId::fromString('00a3052b-6006-41e2-9a72-69d73d21e86f');
        $revoke = PermissionId::fromString('dd7bf32a-0a4a-4e74-8b8c-fd2fdee9c667');

        return new ManagedPolicy(
            [
                new ManagedPermissionDefinition($read, PermissionName::fromString(AdminSessionAdmission::READ), PermissionTier::SUPER_ADMIN_ONLY),
                new ManagedPermissionDefinition($revoke, PermissionName::fromString(AdminSessionAdmission::REVOKE), PermissionTier::SUPER_ADMIN_ONLY)
            ],
            [new ManagedRoleDefinition($role, RoleName::fromString(Role::SUPER_ADMIN_NAME), [$read, $revoke])],
            [$read, $revoke]
        );
    }

    private function invited(UserId $id): bool
    {
        $status = $this->queries->fetch(new FindInvitationDeliveryStatus($id));

        return $status instanceof InvitationDeliveryStatusView && $status->getUserId()->equals($id)
            && $status->getOrigin() === ActivationOrigin::PRIVATE_INVITATION;
    }

    /** @param list<ManagedPolicyChangeAction> $allowed */
    private function assertPolicy(ManagedPolicy $policy, array $allowed): void
    {
        $plan = $this->queries->fetch(new PreviewManagedPolicy($policy));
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
