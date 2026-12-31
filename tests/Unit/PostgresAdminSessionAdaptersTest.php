<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Persistence\Postgres\StoredActivationGrant;
use App\Adapter\Persistence\Repository\EloquentPermissionRepository;
use App\Adapter\Persistence\Repository\EloquentRefreshSessionRepository;
use App\Adapter\Persistence\Repository\EloquentRoleRepository;
use App\Adapter\Persistence\Repository\EloquentUserRepository;
use App\Adapter\Persistence\Repository\PostgresAuditEvidenceRepository;
use App\Adapter\Providers\FightServiceProvider;
use App\Adapter\Providers\FirstAdminServiceProvider;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditSessionRevocation;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditSubject;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\AccessControl\Domain\AccessControl\User\Exception\DuplicateEmailException;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PostgresAdminSessionAdaptersTest extends TestCase
{
    private ?ConnectionResolverInterface $previousResolver;

    protected function setUp(): void
    {
        $this->previousResolver = Model::getConnectionResolver();
        $resolver = new ConnectionResolver(['test' => new PostgresConnection(null)]);
        $resolver->setDefaultConnection('test');
        Model::setConnectionResolver($resolver);
    }

    protected function tearDown(): void
    {
        if ($this->previousResolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->previousResolver);
        }
    }

    private const string INSTANT = '2026-10-24 12:00:00.123456+00:00';

    public function test_user_hydration_preserves_nullable_authority_and_all_revisions(): void
    {
        $role = RoleId::generate();
        $id = UserId::generate();
        $row = (object) [
            'id'                                => $id->toString(),
            'email'                             => 'user@example.test',
            'state'                             => 'pending_activation',
            'created_at'                        => self::INSTANT,
            'updated_at'                        => self::INSTANT,
            'password_hash'                     => null,
            'pending_email'                     => null,
            'authentication_version'            => 2,
            'authentication_authority_revision' => 4,
            'role_ids'                          => json_encode([$role->toString()], JSON_THROW_ON_ERROR),
            'authorization_assignment_revision' => 5,
            'email_change_reservation_revision' => 6,
            'canonical_email_revision'          => 7
        ];
        $connection = $this->connection('select');
        $connection->method('select')->willReturnOnConsecutiveCalls([$row], []);
        $users = new EloquentUserRepository($connection, new EloquentRoleRepository($connection));

        $user = $users->getById($id);

        self::assertSame([2, 4, 5, 6, 7], [$user->getAuthenticationVersion(), $user->getAuthenticationAuthorityRevision(), $user->getAuthorizationAssignmentRevision(), $user->getEmailChangeReservationRevision(), $user->getCanonicalEmailRevision()]);
        self::assertNull($user->getPasswordHash());
        self::assertNull($user->getPendingEmailChange());
        self::assertTrue($user->hasRole($role));
        self::assertNull($users->getByEmail(EmailAddress::fromString('missing@example.test')));
    }

    public function test_role_hydration_retains_the_incarnation_and_exact_permission_identity(): void
    {
        $permission = PermissionId::generate();
        $id = RoleId::generate();
        $revision = RoleRevision::initial()->next();
        [$incarnation, $sequence] = explode(':', $revision->toString());
        $row = (object) [
            'id'             => $id->toString(),
            'name'           => 'ROLE_FIXTURE',
            'managed'        => true,
            'permission_ids' => json_encode([$permission->toString()], JSON_THROW_ON_ERROR),
            'created_at'     => self::INSTANT,
            'updated_at'     => self::INSTANT,
            'incarnation'    => $incarnation,
            'revision'       => (int) $sequence
        ];
        $connection = $this->connection('select');
        $connection->method('select')->willReturnOnConsecutiveCalls([$row], [$row], [], [$row]);
        $roles = new EloquentRoleRepository($connection);

        $role = $roles->getById($id);

        self::assertTrue($role->getRevision()->equals($revision));
        self::assertTrue($role->getPermissionIds()[0]->equals($permission));
        self::assertTrue($role->hasSameState($roles->getByName($role->getName())));
        self::assertNull($roles->getByName(RoleName::fromString('ROLE_MISSING')));
        self::assertSame($id->toString(), $roles->getContainingPermission($permission)[0]->getId()->toString());
    }

    public function test_permission_hydration_preserves_managed_tier_and_timestamp_precision(): void
    {
        $id = PermissionId::generate();
        $connection = $this->connection('select');
        $connection->method('select')->willReturnOnConsecutiveCalls([(object) [
            'id'         => $id->toString(),
            'name'       => 'READ_SESSIONS',
            'managed'    => true,
            'tier'       => 'SUPER_ADMIN_ONLY',
            'created_at' => self::INSTANT,
            'updated_at' => self::INSTANT
        ]], []);
        $repo = new EloquentPermissionRepository($connection);

        $permission = $repo->getById($id);

        self::assertSame('SUPER_ADMIN_ONLY', $permission->getTier()->value);
        self::assertTrue($permission->isManaged());
        self::assertSame('123456', $permission->getUpdatedAt()->format('u'));
        self::assertNull($repo->getByName(PermissionName::fromString('MISSING')));
    }

    public function test_bootstrap_inserts_only_the_pending_user_and_refuses_duplicate_authority(): void
    {
        $user = User::invite(UserId::generate(), EmailAddress::fromString('bootstrap@example.test'), new DateTimeImmutable(self::INSTANT));
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])
            ->onlyMethods(['affectingStatement', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $writes = 0;
        $db->expects(self::exactly(2))->method('affectingStatement')->willReturnCallback(static function (string $sql, array $values) use ($user, &$writes): int {
            self::assertStringContainsString('on conflict do nothing', $sql);
            self::assertContains($user->getId()->toString(), $values);
            self::assertContains('pending_activation', $values);

            return $writes++ === 0 ? 1 : 0;
        });
        $repo = new EloquentUserRepository($db, new EloquentRoleRepository($db));
        $repo->add($user);
        $this->expectException(DuplicateEmailException::class);
        $repo->add($user);
    }

    public function test_user_write_refuses_an_ambient_transaction_free_operation_or_embedded_role(): void
    {
        $now = new DateTimeImmutable(self::INSTANT);
        $user = User::invite(UserId::generate(), EmailAddress::fromString('bootstrap@example.test'), $now);
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])->onlyMethods(['affectingStatement', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturnOnConsecutiveCalls(0, 1);
        $db->expects(self::never())->method('affectingStatement');
        $repo = new EloquentUserRepository($db, new EloquentRoleRepository($db));
        try {
            $repo->add($user);
            self::fail('Write escaped the package transaction.');
        } catch (LogicException $error) {
            self::assertStringContainsString('require a transaction', $error->getMessage());
        }
        $user->assignRole(RoleId::generate(), $now);
        $this->expectExceptionMessage('without roles');
        $repo->add($user);
    }

    #[DataProvider('bootstrapRoleOutcomes')]
    public function test_pending_bootstrap_user_keeps_the_exact_current_role_assignments(string $outcome): void
    {
        $at = new DateTimeImmutable(self::INSTANT);
        $user = User::invite(UserId::generate(), EmailAddress::fromString('bootstrap@example.test'), $at);
        $role = Role::defineManaged(RoleId::generate(), RoleName::fromString('ROLE_USER'), [], $at);
        if ($outcome !== 'mismatched') {
            $user->assignRole($role->getId(), $at);
        }
        [$incarnation, $revision] = explode(':', $role->getRevision()->toString());
        $roleRow = (object) [
            'id'             => $role->getId()->toString(),
            'name'           => 'ROLE_USER',
            'managed'        => true,
            'incarnation'    => $incarnation,
            'revision'       => (int) $revision,
            'permission_ids' => '[]',
            'created_at'     => self::INSTANT,
            'updated_at'     => self::INSTANT
        ];
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])
            ->onlyMethods(['select', 'affectingStatement', 'insert', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $db->expects(self::exactly(match ($outcome) {
            'mismatched' => 0, 'stale' => 1, default => 2
        }))
            ->method('select')->willReturnCallback(static function (string $sql) use ($outcome, $roleRow): array {
                if (str_contains($sql, '"access_roles"')) {
                    self::assertStringContainsString('for update', $sql);

                    return $outcome === 'stale' ? [] : [$roleRow];
                }
                self::assertStringContainsString('pending_email', $sql);

                return [(object) ['exists' => $outcome === 'reserved']];
            });
        $db->expects($outcome === 'persisted' ? self::once() : self::never())->method('affectingStatement')->with(self::stringContains('"access_users"'))->willReturn(1);
        $db->expects($outcome === 'persisted' ? self::once() : self::never())->method('insert')->with(
            self::stringContains('"access_user_roles"'),
            [$role->getId()->toString(), $user->getId()->toString()]
        )->willReturn(true);
        if ($outcome === 'reserved') {
            $this->expectException(DuplicateEmailException::class);
        }

        self::assertSame($outcome === 'persisted', new EloquentUserRepository($db, new EloquentRoleRepository($db))->addWithRoleAssignments($user, [$role]));
    }

    #[DataProvider('bootstrapRoleOutcomes')]
    public function test_pending_bootstrap_user_writes_only_the_exact_validated_assignments(string $outcome): void
    {
        $at = new DateTimeImmutable(self::INSTANT);
        $user = User::invite(UserId::generate(), EmailAddress::fromString('bootstrap@example.test'), $at);
        $role = Role::defineManaged(RoleId::generate(), RoleName::fromString('ROLE_USER'), [], $at);
        if ($outcome !== 'mismatched') {
            $user->assignRole($role->getId(), $at);
        }
        $roles = self::createMock(RoleRepository::class);
        $roles->expects($outcome === 'mismatched' ? self::never() : self::once())->method('validateCurrent')
            ->with(self::identicalTo($role))->willReturn($outcome !== 'stale');

        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])
            ->onlyMethods(['select', 'affectingStatement', 'insert', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $db->expects(in_array($outcome, ['reserved', 'persisted'], true) ? self::once() : self::never())
            ->method('select')->with(self::stringContains('pending_email'), ['bootstrap@example.test'])
            ->willReturn([(object) ['exists' => $outcome === 'reserved']]);
        $writes = $outcome === 'persisted' ? self::once() : self::never();
        $db->expects($writes)->method('affectingStatement')->with(self::stringContains('"access_users"'))->willReturn(1);
        $db->expects($outcome === 'persisted' ? self::once() : self::never())->method('insert')->with(
            self::stringContains('"access_user_roles"'),
            [$role->getId()->toString(), $user->getId()->toString()]
        )->willReturn(true);
        if ($outcome === 'reserved') {
            $this->expectException(DuplicateEmailException::class);
        }

        self::assertSame($outcome === 'persisted', new EloquentUserRepository($db, $roles)->addWithRoleAssignments($user, [$role]));
    }

    public static function bootstrapRoleOutcomes(): iterable
    {
        foreach (['mismatched', 'stale', 'reserved', 'persisted'] as $outcome) {
            yield $outcome => [$outcome];
        }
    }

    public function test_assignment_fences_the_current_user_snapshot_and_every_role_reference(): void
    {
        $id = UserId::generate();
        $role = RoleId::generate();
        $at = new DateTimeImmutable(self::INSTANT);
        $email = EmailAddress::fromString('user@example.test');
        $user = User::invite($id, $email, $at);
        $successor = clone $user;
        $successor->assignRole($role, $at->modify('+1 second'));
        $row = (object) [
            'id'                                => $id->toString(),
            'email'                             => $email->toString(),
            'state'                             => 'pending_activation',
            'created_at'                        => self::INSTANT,
            'updated_at'                        => self::INSTANT,
            'password_hash'                     => null,
            'pending_email'                     => null,
            'authentication_version'            => 1,
            'authentication_authority_revision' => 0,
            'role_ids'                          => '[]',
            'authorization_assignment_revision' => 0,
            'email_change_reservation_revision' => 0,
            'canonical_email_revision'          => 0
        ];
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])
            ->onlyMethods(['select', 'update', 'insert', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $available = false;
        $db->method('select')->willReturnCallback(static function (string $sql, array $bindings) use ($row, $role, &$available): array {
            if (str_contains($sql, '"access_roles"')) {
                self::assertStringContainsString('for share', $sql);
                self::assertSame([$role->toString()], $bindings);

                return $available ? [(object) ['id' => $role->toString()]] : [];
            }
            if (str_contains($sql, 'exists')) {
                self::assertSame([$role->toString()], $bindings);

                return [(object) ['exists' => $available]];
            }
            self::assertSame([$row->id], $bindings);

            return [$row];
        });
        $db->expects(self::once())->method('update')->willReturn(1);
        $db->expects(self::once())->method('insert')->with(self::stringContains('"access_user_roles"'), [$id->toString(), $role->toString()])->willReturn(true);
        $repo = new EloquentUserRepository($db, new EloquentRoleRepository($db));
        $stale = User::invite($id, $email, $at->modify('-1 second'));

        self::assertFalse($repo->hasRoleAssignment($role));
        self::assertFalse($repo->replaceRoleAssignments($stale, $successor));
        self::assertFalse($repo->replaceRoleAssignments($user, $user));
        $differentUser = User::invite($id, EmailAddress::fromString('different@example.test'), $at);
        $differentUser->assignRole($role, $at->modify('+1 second'));
        self::assertFalse($repo->replaceRoleAssignments($user, $differentUser));
        self::assertFalse($repo->replaceRoleAssignments($user, $successor));
        $available = true;
        self::assertTrue($repo->replaceRoleAssignments($user, $successor));
    }

    #[DataProvider('authenticationTransitions')]
    public function test_session_issue_only_writes_under_the_exact_current_user_fence(string $operation, bool $write): void
    {
        $at = new DateTimeImmutable(self::INSTANT);
        $id = UserId::generate();
        $user = User::invite($id, EmailAddress::fromString('authentication@example.test'), $at);
        $password = PasswordHash::fromString(password_hash('synthetic fixture', PASSWORD_BCRYPT, ['cost' => 4]));
        if ($operation === 'login') {
            $user->activate($password, $at);
        }
        $successor = clone $user;
        $session = RefreshSession::start(RefreshSessionId::generate(), $id, RefreshCredential::fromString(str_repeat('a', 64)), $at, $at->modify('+1 hour'), $at->modify('+1 day'), 1, false);
        if ($operation === 'login') {
            $successor->recordSuccessfulLogin($at);
        } else {
            $successor->activate($password, $at);
        }
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])
            ->onlyMethods(['select', 'update', 'insert', 'transaction', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $row = (object) [
            'id'                                => $id->toString(),
            'email'                             => $user->getEmail()->toString(),
            'state'                             => $user->getState()->value,
            'created_at'                        => self::INSTANT,
            'updated_at'                        => self::INSTANT,
            'password_hash'                     => $user->getPasswordHash()?->toString(),
            'pending_email'                     => null,
            'authentication_version'            => 1,
            'authentication_authority_revision' => $user->getAuthenticationAuthorityRevision(),
            'role_ids'                          => '[]',
            'authorization_assignment_revision' => 0,
            'email_change_reservation_revision' => 0,
            'canonical_email_revision'          => 0
        ];
        $db->method('select')->willReturnCallback(static function (string $sql, array $bindings) use ($row): array {
            self::assertSame([$row->id], $bindings);
            if (! str_contains($sql, 'role_ids')) {
                self::assertStringContainsString('for update', $sql);
            }

            return [$row];
        });
        $db->expects(self::once())->method('transaction')->willReturnCallback(static fn (callable $transaction): bool => $transaction());
        $db->expects(self::once())->method('update')->with(self::stringContains('"access_users"'))->willReturn((int) $write);
        $insertions = [];
        $db->expects(self::exactly($write ? 2 : 0))->method('insert')->willReturnCallback(static function (string $sql, array $values) use (&$insertions): bool {
            $insertions[] = [$sql, $values];

            return true;
        });
        $repo = new EloquentUserRepository($db, new EloquentRoleRepository($db));
        self::assertFalse($repo->replaceAuthenticationAuthorityAndAddRefreshSession($user, $successor, self::session()));
        if ($operation === 'activation') {
            self::assertFalse($repo->replaceAuthenticationAuthorityAndAddRefreshSession($user, $user, $session));
        }
        $row->authentication_authority_revision++;
        self::assertFalse($repo->replaceAuthenticationAuthorityAndAddRefreshSession($user, $successor, $session));
        $row->authentication_authority_revision--;
        $unexpected = clone $successor;
        $unexpected->assignRole(RoleId::generate(), $at);
        self::assertFalse($repo->replaceAuthenticationAuthorityAndAddRefreshSession($user, $unexpected, $session));
        self::assertSame($write, $repo->replaceAuthenticationAuthorityAndAddRefreshSession($user, $successor, $session));
        if ($write) {
            self::assertStringContainsString('"access_refresh_sessions"', $insertions[0][0]);
            self::assertSame([$session->getId()->toString(), $id->toString(), StoredActivationGrant::timestamp($at)], array_slice($insertions[0][1], 0, 3));
            self::assertStringContainsString('"access_session_digests"', $insertions[1][0]);
            self::assertSame([$session->getId()->toString(), $session->getCredentialDigest()], $insertions[1][1]);
        }
    }

    public static function authenticationTransitions(): iterable
    {
        yield 'activation' => ['activation', true];
        yield 'login' => ['login', true];
        yield 'update refused' => ['activation', false];
    }

    public function test_bootstrap_policy_fences_and_verifies_existing_definitions_without_rewriting_them(): void
    {
        $now = new DateTimeImmutable(self::INSTANT);
        $permission = Permission::defineManaged(PermissionId::generate(), PermissionName::fromString('READ_SESSIONS'), PermissionTier::SUPER_ADMIN_ONLY, $now);
        $role = Role::defineManaged(RoleId::generate(), RoleName::fromString(Role::SUPER_ADMIN_NAME), [$permission->getId()], $now);
        [$incarnation, $revision] = explode(':', $role->getRevision()->toString());
        $permissionRow = (object) [
            'id'         => $permission->getId()->toString(),
            'name'       => 'READ_SESSIONS',
            'tier'       => 'SUPER_ADMIN_ONLY',
            'managed'    => true,
            'created_at' => self::INSTANT,
            'updated_at' => self::INSTANT
        ];
        $roleRow = (object) [
            'id'             => $role->getId()->toString(),
            'name'           => Role::SUPER_ADMIN_NAME,
            'managed'        => true,
            'incarnation'    => $incarnation,
            'revision'       => (int) $revision,
            'permission_ids' => json_encode([$permissionRow->id], JSON_THROW_ON_ERROR),
            'created_at'     => self::INSTANT,
            'updated_at'     => self::INSTANT
        ];
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])
            ->onlyMethods(['select', 'insert', 'update'])->getMock();
        $db->method('select')->willReturnCallback(static function (string $sql, array $bindings) use ($permissionRow, $roleRow): array {
            if (str_contains($sql, '"id" =')) {
                self::assertStringContainsString('for update', $sql);
            } else {
                self::assertSame([true], $bindings);
            }

            return [str_contains($sql, '"access_permissions"') ? $permissionRow : $roleRow];
        });
        $db->expects(self::exactly(3))->method('insert')->willReturn(true);
        $db->expects(self::never())->method('update');
        $roles = new EloquentRoleRepository($db);
        $permissions = new EloquentPermissionRepository($db);
        $permissions->add($permission);
        $roles->add($role);

        self::assertTrue($roles->replace($role, $roles->getManaged()[0]));
        self::assertTrue($permissions->replace($permission, $permissions->getManaged()[0]));
        $renamed = $permission->reconcileManaged(PermissionName::fromString('OTHER'), $permission->getTier(), $now->modify('+1 second'));
        self::assertFalse($permissions->replace($permission, $renamed));
    }

    public function test_session_reads_scope_credentials_and_an_empty_page_retains_its_total(): void
    {
        $credential = RefreshCredential::fromString(bin2hex(random_bytes(32)));
        $id = RefreshSessionId::generate();
        $owner = UserId::generate();
        $now = new DateTimeImmutable(self::INSTANT);
        $session = (object) [
            'id'                     => $id->toString(),
            'user_id'                => $owner->toString(),
            'digest'                 => $credential->digest(),
            'history'                => '[]',
            'created_at'             => self::INSTANT,
            'last_activity_at'       => self::INSTANT,
            'rotated_at'             => null,
            'idle_expires_at'        => $now->modify('+1 hour')->format('Y-m-d H:i:s.uP'),
            'absolute_expires_at'    => $now->modify('+1 day')->format('Y-m-d H:i:s.uP'),
            'authentication_version' => 3,
            'remembered'             => true,
            'revision'               => 7,
            'revoked'                => false
        ];
        $connection = $this->connection('select');
        $connection->method('select')->willReturnCallback(static fn (string $sql, array $bindings): array => match (true) {
            str_contains($sql, 'count(*)') && $bindings === [$owner->toString(), false, self::INSTANT, self::INSTANT] => [(object) ['aggregate' => 1]],
            str_contains($sql, 'limit 1 offset 6') && $bindings === [$owner->toString(), false, self::INSTANT, self::INSTANT] => [$session],
            str_ends_with($sql, 'limit 1 offset 0') && $bindings === [$owner->toString(), false, self::INSTANT, self::INSTANT] => [$session],
            str_contains($sql, '"d"."history_ordinal" is null') && $bindings === [$credential->digest()] => [$session],
            str_contains($sql, '"d"."history_ordinal" is not null') && $bindings === [$credential->digest()] => [],
            $bindings === [$id->toString()] => [$session],
            default => self::fail('The read escaped its expected identity or page scope.'),
        });
        $sessions = new EloquentRefreshSessionRepository($connection);

        self::assertSame(7, $sessions->getById($id)->getRevision());
        self::assertSame($id->toString(), $sessions->getByCredential($credential)->getId()->toString());
        self::assertNull($sessions->getByUsedCredential($credential));
        self::assertSame($id->toString(), $sessions->getByUserId($owner, $now, new Pagination(1, 1))->records()->toArray()[0]->getId()->toString());
        $outOfRange = $sessions->getByUserId($owner, $now, new Pagination(7, 1));
        self::assertSame(1, $outOfRange->totalRecords());
        self::assertTrue($outOfRange->isEmpty());
    }

    public function test_only_the_exact_revocation_successor_reaches_the_conditional_write(): void
    {
        $session = self::session();
        $connection = $this->connection('update');
        $connection->expects(self::once())->method('update')->with(
            'update "access_refresh_sessions" set "revoked" = ?, "revision" = ? where "access_refresh_sessions"."id" = ? and "user_id" = ? and "revision" = ?',
            [true, 1, $session->getId()->toString(), $session->getUserId()->toString(), 0]
        )->willReturn(0);
        $repo = new EloquentRefreshSessionRepository($connection);

        self::assertFalse($repo->replace($session, self::session()->revoke()));
        self::assertFalse($repo->replace($session, $session->revoke()));
    }

    public function test_audit_requires_an_active_transaction(): void
    {
        $connection = self::createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects(self::never())->method('getPdo');
        $this->expectException(LogicException::class);

        new PostgresAuditEvidenceRepository($connection)->add(self::evidence());
    }

    public function test_audit_writes_the_canonical_evidence_on_transaction_pdo_without_dispatching_a_query_event(): void
    {
        $evidence = self::evidence();
        $statement = self::createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->with([
            $evidence->getId()->toString(), json_encode($evidence->toArray(), JSON_THROW_ON_ERROR)
        ])->willReturn(true);

        new PostgresAuditEvidenceRepository($this->auditConnection($statement))->add($evidence);
    }

    public function test_audit_driver_error_is_not_retained_by_the_application_exception(): void
    {
        $statement = self::createStub(PDOStatement::class);
        $statement->method('execute')->willThrowException(new PDOException('Rejected restricted row contents.'));
        try {
            new PostgresAuditEvidenceRepository($this->auditConnection($statement))->add(self::evidence());
            self::fail('A failed append returned normally.');
        } catch (RuntimeException $failure) {
            self::assertSame('Restricted audit could not be recorded.', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    public function test_admin_composition_resolves_on_postgres_without_opening_a_connection(): void
    {
        $app = new Application();
        $app->instance(Connection::class, $this->connection('select'));
        $app->instance(AuthenticationContextProvider::class, self::createStub(AuthenticationContextProvider::class));
        $app->instance(Clock::class, self::createStub(Clock::class));
        new FightServiceProvider($app)->register();
        new FirstAdminServiceProvider($app)->register();
        $app->instance(EventDispatcher::class, self::createStub(EventDispatcher::class));
        $app->instance(TransactionalUnitOfWork::class, self::createStub(TransactionalUnitOfWork::class));

        self::assertInstanceOf(RevokeSessionHandler::class, $app->make(RevokeSessionHandler::class));
    }

    public function test_rotation_requires_an_actual_transaction(): void
    {
        $session = self::session();
        $replacement = $session->rotate(RefreshCredential::fromString(str_repeat('b', 64)), $session->getCreatedAt(), $session->getIdleExpiresAt());
        $this->expectExceptionMessage('Session rotation requires a transaction.');

        new EloquentRefreshSessionRepository($this->connection('select'))->replace($session, $replacement);
    }

    public function test_rotation_appends_the_former_current_digest_after_the_session_compare(): void
    {
        $session = self::session();
        $replacement = $session->rotate(RefreshCredential::fromString(str_repeat('b', 64)), $session->getCreatedAt(), $session->getIdleExpiresAt());
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])
            ->onlyMethods(['select', 'update', 'insert', 'transaction', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $db->method('transaction')->willReturnCallback(static fn (callable $transaction): bool => $transaction());
        $db->expects(self::exactly(2))->method('select')->willReturn([(object) ['aggregate' => 3]]);
        $updates = [];
        $db->expects(self::exactly(5))->method('update')->willReturnCallback(static function (string $sql, array $values) use (&$updates): int {
            $updates[] = [$sql, $values];

            return in_array(count($updates), [3, 5], true) ? 0 : 1;
        });
        $db->expects(self::once())->method('insert')->with(self::stringContains('"access_session_digests"'), [$session->getId()->toString(), $replacement->getCredentialDigest()])->willReturn(true);
        $repository = new EloquentRefreshSessionRepository($db);

        self::assertFalse($repository->replace($session, $session));
        self::assertFalse($repository->replace($session->revoke(), $replacement));
        self::assertTrue($repository->replace($session, $replacement));
        self::assertStringContainsString('"revision" = ?', $updates[0][0]);
        self::assertSame([4, $session->getId()->toString(), $session->getCredentialDigest()], $updates[1][1]);
        self::assertFalse($repository->replace($session, $replacement));
        $this->expectExceptionMessage('The expected current session digest no longer matches storage.');
        $repository->replace($session, $replacement);
    }

    public function test_non_postgres_connection_is_refused_before_resolving_authentication(): void
    {
        $app = new Application();
        $app->instance(Connection::class, new Connection(null));
        new FightServiceProvider($app)->register();
        $this->expectExceptionMessage('Admin session authority requires PostgreSQL.');

        $app->make(RevokeSessionHandler::class);
    }

    #[DataProvider('outsideScope')]
    public function test_ports_fail_closed_for_operations_outside_the_slice(string $repository, string $method, array $arguments): void
    {
        $connection = $this->connection('select');
        $repo = $repository === EloquentUserRepository::class ? new EloquentUserRepository(
            $connection,
            new EloquentRoleRepository($connection)
        ) : new $repository($connection);
        $this->expectException(LogicException::class);

        $repo->$method(...$arguments);
    }

    public static function outsideScope(): iterable
    {
        $at = new DateTimeImmutable(self::INSTANT);
        $page = new Pagination(1, 10);
        $user = User::invite(UserId::generate(), EmailAddress::fromString('user@example.test'), $at);
        $role = Role::define(RoleId::generate(), RoleName::fromString('ROLE_FIXTURE'), [], $at);
        $permission = Permission::define(PermissionId::generate(), PermissionName::fromString('FIXTURE'), $at);
        $refused = [
            EloquentUserRepository::class           => [
                'validateRecoveryAuthority'      => [$user],
                'replaceAuthenticationAuthority' => [$user, $user],
                'replaceEmailChangeReservation'  => [$user, $user],
                'replaceEmailChangeConfirmation' => [$user, $user],
                'replacePendingInvitationEmail'  => [$user, $user],
                'replacePendingRegistration'     => [$user, $user],
                'replaceLifecycleState'          => [$user, $user],
                'getAll'                         => [$page]
            ],
            EloquentRoleRepository::class           => [
                'getAll'                        => [$page],
                'validatePermissionReference'   => [$permission->getId()],
                'validateCustomPermissionGrant' => [$permission],
                'remove'                        => [$role]
            ],
            EloquentPermissionRepository::class     => [
                'getAll'              => [$page],
                'hasFeatureReference' => [$permission->getId()],
                'remove'              => [$permission]
            ],
            EloquentRefreshSessionRepository::class => ['getAllActiveByUserId' => [$user->getId(), $at]]
        ];
        foreach ($refused as $repository => $methods) {
            foreach ($methods as $method => $arguments) {
                yield $repository.'::'.$method => [$repository, $method, $arguments];
            }
        }
    }

    private function auditConnection(PDOStatement $statement): Connection
    {
        $pdo = self::createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->with('insert into access_restricted_audit (id, evidence) values (?, ?)')->willReturn($statement);
        $connection = self::createMock(Connection::class);
        $connection->method('getPdo')->willReturn($pdo);
        $connection->method('transactionLevel')->willReturn(1);
        $connection->expects(self::never())->method('insert');

        return $connection;
    }

    private function connection(string $method): PostgresConnection
    {
        return $this->getMockBuilder(PostgresConnection::class)
            ->setConstructorArgs([null, 'unit-test', '', ['driver' => 'pgsql']])->onlyMethods([$method])->getMock();
    }

    private static function session(): RefreshSession
    {
        $at = new DateTimeImmutable(self::INSTANT);

        return RefreshSession::start(
            RefreshSessionId::generate(),
            UserId::generate(),
            RefreshCredential::fromString(bin2hex(random_bytes(32))),
            $at,
            $at->modify('+1 hour'),
            $at->modify('+1 day'),
            1,
            false
        );
    }

    private static function evidence(): AuditEvidence
    {
        $reason = SessionRevocationReason::fromString('Restricted unit fixture reason');

        return AuditEvidence::record(
            UserId::generate(),
            new AuditSubject(UserId::generate()),
            AuditAction::SESSION_ADMINISTRATIVELY_REVOKED,
            new DateTimeImmutable(self::INSTANT),
            new AuditSessionRevocation(RefreshSessionId::generate(), 0, 1, $reason),
            null
        );
    }
}
