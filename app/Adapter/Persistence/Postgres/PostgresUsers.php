<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Postgres;

use App\Adapter\Models\UserRecord;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Database\Connection;
use LogicException;

final readonly class PostgresUsers implements UserRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function getById(UserId $id): ?User
    {
        return $this->find('id', $id->toString());
    }

    public function getByEmail(EmailAddress $email): ?User
    {
        return $this->find('canonical_email', $email->canonical());
    }

    public function hasRoleAssignment(RoleId $roleId): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function validateRecoveryAuthority(User $expected): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replaceAuthenticationAuthority(User $expected, User $replacement): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replaceAuthenticationAuthorityAndAddRefreshSession(User $expected, User $replacement, RefreshSession $session): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function validateRoleAssignmentReference(RoleId $roleId): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replaceRoleAssignments(User $expected, User $replacement): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replaceEmailChangeReservation(User $expected, User $replacement): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replaceEmailChangeConfirmation(User $expected, User $replacement): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replacePendingInvitationEmail(User $expected, User $replacement): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replacePendingRegistration(User $expected, User $replacement): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replaceLifecycleState(User $expected, User $replacement): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function getAll(Pagination $pagination): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function add(User $user): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    /** @param list<Role> $expectedRoles */
    public function addWithRoleAssignments(User $user, array $expectedRoles): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    private function find(string $field, string $value): ?User
    {
        $row = $this->connection->table('access_users as u')->useWritePdo()->select('u.*')->selectRaw(
            'to_json(array(select role_id from access_user_roles where user_id = u.id order by role_id)) as role_ids'
        )->where($field, $value)->first();

        return $row === null ? null : StoredUser::hydrate(new UserRecord()->setRawAttributes((array) $row));
    }
}
