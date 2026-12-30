<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository;

use App\Adapter\Models\RoleRecord;
use App\Adapter\Models\UserRecord;
use App\Adapter\Persistence\Postgres\StoredActivationGrant;
use App\Adapter\Persistence\Postgres\StoredUser;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\Exception\DuplicateEmailException;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class EloquentUserRepository implements UserRepository
{
    /**
     * Constructs EloquentUserRepository
     */
    public function __construct(private Connection $connection, private RoleRepository $roleRepository)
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

    public function hasRoleAssignment(RoleId $roleId): bool
    {
        return $this->connection->table('access_user_roles')->useWritePdo()->where('role_id', $roleId->toString())->exists();
    }

    public function validateRecoveryAuthority(User $expected): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replaceAuthenticationAuthority(User $expected, User $replacement): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replaceAuthenticationAuthorityAndAddRefreshSession(User $expected, User $replacement, RefreshSession $session): bool
    {
        $this->requireTransaction();
        if (
            ! $session->getUserId()->equals($expected->getId()) || $session->getAuthenticationVersion() !== $replacement->getAuthenticationVersion()
            || $session->getRevision() !== 0 || $session->isRevoked()
        ) {
            return false;
        }
        $password = $replacement->getPasswordHash();
        if ($password === null || ! in_array($expected->getState(), [UserState::PENDING_ACTIVATION, UserState::ACTIVE], true)) {
            return false;
        }

        $row = $this->records()->whereKey($expected->getId()->toString());
        $row->lockForUpdate()->first(['id']);
        $stored = $this->getById($expected->getId());
        if ($stored === null || self::fields($stored) !== self::fields($expected) || self::roles($stored) !== self::roles($expected)) {
            return false;
        }
        $next = clone $stored;
        $at = $session->getCreatedAt();
        if ($stored->getState() === UserState::PENDING_ACTIVATION) {
            $next->activate($password, $at);
        } else {
            $next->recordSuccessfulLogin($at, $stored->getPasswordHash()?->toString() === $password->toString() ? null : $password);
        }
        $fields = self::fields($replacement);
        if (self::fields($next) !== $fields || self::roles($next) !== self::roles($replacement)) {
            return false;
        }

        // Keep the User write and both parts of the new session atomic even if an insert fails.
        return $this->connection->transaction(function () use ($row, $fields, $session, $at): bool {
            $id = $session->getId()->toString();
            $updated = $row->update([
                'state'                             => $fields['state'],
                'password_hash'                     => $fields['password_hash'],
                'authentication_authority_revision' => $fields['authentication_authority_revision'],
                'updated_at'                        => $fields['updated_at']
            ]);
            if ($updated !== 1) {
                return false;
            }
            $this->connection->table('access_refresh_sessions')->insert([
                'id'                     => $id,
                'user_id'                => $session->getUserId()->toString(),
                'created_at'             => StoredActivationGrant::timestamp($at),
                'last_activity_at'       => StoredActivationGrant::timestamp($at),
                'idle_expires_at'        => StoredActivationGrant::timestamp($session->getIdleExpiresAt()),
                'absolute_expires_at'    => StoredActivationGrant::timestamp($session->getAbsoluteExpiresAt()),
                'authentication_version' => $session->getAuthenticationVersion(),
                'remembered'             => $session->isRemembered(),
                'revoked'                => false,
                'revision'               => 0
            ]);
            $this->connection->table('access_session_digests')->insert(['session_id' => $id, 'digest' => $session->getCredentialDigest()]);

            return true;
        });
    }

    public function validateRoleAssignmentReference(RoleId $roleId): bool
    {
        $this->requireTransaction();

        return new Builder($this->connection->query())->setModel(new RoleRecord())
            ->whereKey($roleId->toString())->sharedLock()->first(['id']) !== null;
    }

    public function replaceRoleAssignments(User $expected, User $replacement): bool
    {
        $this->requireTransaction();
        $id = $expected->getId()->toString();
        $row = $this->records()->whereKey($id);
        $row->lockForUpdate()->first(['id']);
        $stored = $this->getById($expected->getId());
        if ($stored === null || self::fields($stored) !== self::fields($expected) || self::roles($stored) !== self::roles($expected)) {
            return false;
        }
        $roles = $replacement->getRoleIds();
        $added = array_diff(self::roles($replacement), self::roles($stored));
        if (count($added) !== 1 || count($roles) !== count($stored->getRoleIds()) + 1) {
            return false;
        }
        $next = clone $stored;
        $newRole = RoleId::fromString(reset($added));
        if (! $next->assignRole($newRole, $replacement->getUpdatedAt()) || self::fields($next) !== self::fields($replacement)) {
            return false;
        }
        foreach ($roles as $role) {
            if (! $this->validateRoleAssignmentReference($role)) {
                return false;
            }
        }
        $row->update([
            'authorization_assignment_revision' => $replacement->getAuthorizationAssignmentRevision(),
            'updated_at'                        => self::fields($replacement)['updated_at']
        ]);
        $this->connection->table('access_user_roles')->insert(['user_id' => $id, 'role_id' => $newRole->toString()]);

        return true;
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

    public function add(User $user): void
    {
        $this->requireTransaction();
        if ($user->getState() !== UserState::PENDING_ACTIVATION || $user->getRoleIds() !== []) {
            throw new LogicException('This entry only adds pending invitations without roles.');
        }
        $this->insertPendingUser($user);
    }

    /**
     * Adds a pending user with their validated role assignments
     *
     * @param  list<Role>  $expectedRoles
     */
    public function addWithRoleAssignments(User $user, array $expectedRoles): bool
    {
        $this->requireTransaction();
        $expected = array_map(static fn (Role $role): string => $role->getId()->toString(), $expectedRoles);
        sort($expected);
        if (
            $user->getState() !== UserState::PENDING_ACTIVATION
            || $expected === [] || $expected !== self::roles($user)
        ) {
            return false;
        }

        foreach ($expectedRoles as $role) {
            if (! $this->roleRepository->validateCurrent($role)) {
                return false;
            }
        }
        $canonicalEmail = $user->getEmail()->canonical();
        if ($this->records()->whereRaw('lower(pending_email collate "C") = ?', [$canonicalEmail])->exists()) {
            throw new DuplicateEmailException('The pending invitation conflicts with a reserved address.');
        }

        $this->insertPendingUser($user);
        $this->connection->table('access_user_roles')->insert(array_map(
            static fn (string $role): array => ['user_id' => $user->getId()->toString(), 'role_id' => $role],
            $expected
        ));

        return true;
    }

    /** @return list<string> */
    private static function roles(User $user): array
    {
        $roles = array_map(static fn (RoleId $id): string => $id->toString(), $user->getRoleIds());
        sort($roles);

        return $roles;
    }

    /** @return array<string, string|int|null> */
    private static function fields(User $user): array
    {
        return [
            'id'                                => $user->getId()->toString(),
            'email'                             => $user->getEmail()->toString(),
            'state'                             => $user->getState()->value,
            'password_hash'                     => $user->getPasswordHash()?->toString(),
            'pending_email'                     => $user->getPendingEmailChange()?->toString(),
            'authentication_version'            => $user->getAuthenticationVersion(),
            'authentication_authority_revision' => $user->getAuthenticationAuthorityRevision(),
            'authorization_assignment_revision' => $user->getAuthorizationAssignmentRevision(),
            'email_change_reservation_revision' => $user->getEmailChangeReservationRevision(),
            'canonical_email_revision'          => $user->getCanonicalEmailRevision(),
            'created_at'                        => StoredActivationGrant::timestamp($user->getCreatedAt()),
            'updated_at'                        => StoredActivationGrant::timestamp($user->getUpdatedAt())
        ];
    }

    private function insertPendingUser(User $user): void
    {
        if ($this->records()->insertOrIgnore(self::fields($user)) !== 1) {
            throw new DuplicateEmailException('The pending invitation conflicts with existing authority.');
        }
    }

    private function requireTransaction(): void
    {
        if ($this->connection->transactionLevel() === 0) {
            throw new LogicException('User authority writes require a transaction.');
        }
    }

    private function find(string $field, string $value): ?User
    {
        // Read user and role membership from one authoritative statement snapshot.
        $records = $this->records();
        $records->getQuery()->select('access_users.*')->selectRaw(
            'to_json(array(select role_id from access_user_roles where user_id = access_users.id order by role_id)) as role_ids'
        );
        $record = $records->where($field, $value)->first();

        return $record === null ? null : StoredUser::hydrate($record);
    }

    /** @return Builder<UserRecord> */
    private function records(): Builder
    {
        return new Builder($this->connection->query()->useWritePdo())->setModel(new UserRecord());
    }
}
