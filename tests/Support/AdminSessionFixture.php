<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\AdmittedSessionOperation;
use App\Application\AccessControl\Admission\RefreshSession\RequireAdminRevocationAdmission;
use App\Application\AccessControl\Admission\RefreshSession\SessionOperationAuthorization;
use Closure;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContext;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\QueryHandler\ListActiveSessionsHandler;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Messaging\Command\Sync\Routing\ServiceAwareCommandRouter;
use Fight\Common\Adapter\Messaging\Command\Sync\RoutingCommandBus;
use Fight\Common\Adapter\Messaging\Query\Routing\ServiceAwareQueryRouter;
use Fight\Common\Adapter\Messaging\Query\RoutingQueryBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Container\Container;
use PHPUnit\Framework\MockObject\Stub;

final class AdminSessionFixture
{
    public readonly DateTimeImmutable $now;
    public readonly RoleId $roleId;
    public ?AuthenticationContext $identity = null;
    public ?Role $role = null;
    /** @var array<string, User> */
    public array $users = [];
    /** @var array<string, RefreshSession> */
    public array $sessions = [];
    /** @var array<string, Permission> */
    public array $permissions = [];
    public int $pageReads = 0;
    public int $writes = 0;
    public bool $rejectReplacement = false;
    public readonly AdminSessionAdmission $admission;
    /** @var (Closure(UserId, RefreshSessionId): SecurityContext)|null */
    public ?Closure $requestAdmission = null;

    private readonly RefreshSessionRepository $repository;
    private readonly Clock $clock;
    private readonly AuditEvidenceRepository $audit;

    /** @param Closure(class-string): Stub $stub */
    public function __construct(Closure $stub)
    {
        $this->audit = $stub(AuditEvidenceRepository::class);
        $this->now = new DateTimeImmutable('2026-10-24T12:00:00+00:00');
        $this->roleId = RoleId::generate();

        $users = $stub(UserRepository::class);
        $users->method('getById')->willReturnCallback(fn (UserId $id): ?User => $this->users[$id->toString()] ?? null);
        $roles = $stub(RoleRepository::class);
        $roles->method('getByName')->willReturnCallback(fn (): ?Role => $this->role);
        $roles->method('getByIds')->willReturnCallback(fn (array $ids): array => $ids === [] ? [] : [$this->role]);
        $permissions = $stub(PermissionRepository::class);
        $permissions->method('getByIds')->willReturnCallback(fn (array $ids): array => array_values(array_filter(
            $this->permissions,
            static fn (Permission $permission): bool => in_array($permission->getId(), $ids, true)
        )));
        $permissions->method('getByName')->willReturnCallback(
            fn (PermissionName $name): ?Permission => $this->permissions[$name->toString()] ?? null
        );
        $authentication = $stub(AuthenticationContextProvider::class);
        $authentication->method('getAuthenticationContext')->willReturnCallback(
            fn (): AuthenticationContext => $this->identity ?? throw new PrincipalResolutionException('Fixture authentication is absent.')
        );
        $this->clock = $stub(Clock::class);
        $this->clock->method('now')->willReturn($this->now);
        $this->repository = $stub(RefreshSessionRepository::class);
        $this->repository->method('getById')->willReturnCallback(
            fn (RefreshSessionId $id): ?RefreshSession => $this->sessions[$id->toString()] ?? null
        );
        $this->repository->method('getByUserId')->willReturnCallback($this->page(...));
        $this->repository->method('replace')->willReturnCallback($this->replace(...));

        $this->admission = new AdminSessionAdmission(
            $authentication,
            $users,
            $this->repository,
            $roles,
            $permissions,
            $this->clock,
            fn (UserId $target, RefreshSessionId $session): SecurityContext => ($this->requestAdmission)($target, $session)
        );
    }

    public function entry(
        TransactionalUnitOfWork $transaction,
        EventDispatcher $events
    ): TrustedAdminSessionCalls {
        $admitted = new AdmittedSessionOperation();
        $container = new Container();
        $container->instance(ListActiveSessionsHandler::class, new ListActiveSessionsHandler(
            $this->repository,
            $this->clock,
            new SessionOperationAuthorization($admitted, ListActiveSessions::class)
        ));
        $handler = new RevokeSessionHandler(
            $this->repository,
            $this->clock,
            new SessionOperationAuthorization($admitted, RevokeSession::class),
            $transaction,
            $events,
            $this->audit
        );
        $container->instance(RequireAdminRevocationAdmission::class, new RequireAdminRevocationAdmission($this->admission, $admitted, static fn () => $handler));
        $queries = new ServiceAwareQueryRouter($container);
        $queries->registerHandler(ListActiveSessions::class, ListActiveSessionsHandler::class);
        $commands = new ServiceAwareCommandRouter($container);
        $commands->registerHandler(RevokeSession::class, RequireAdminRevocationAdmission::class);

        return new TrustedAdminSessionCalls($this->admission, $admitted, new RoutingQueryBus($queries), new RoutingCommandBus($commands));
    }

    public function user(string $name, bool $admin = false): User
    {
        $user = User::invite(UserId::generate(), EmailAddress::fromString($name.'@example.test'), $this->now);
        $user->activate(PasswordHash::fromString(password_hash('fixture-password', PASSWORD_BCRYPT, ['cost' => 4])), $this->now);
        if ($admin) {
            $user->replaceRoleAssignments([$this->roleId], $this->now);
        }

        return $this->users[$user->getId()->toString()] = $user;
    }

    public function session(User $user, ?RefreshSessionId $id = null): RefreshSession
    {
        $session = RefreshSession::start(
            $id ?? RefreshSessionId::generate(),
            $user->getId(),
            RefreshCredential::fromString(str_repeat('ab', 32)),
            $this->now,
            $this->now->modify('+1 hour'),
            $this->now->modify('+1 day'),
            $user->getAuthenticationVersion(),
            false
        );

        return $this->sessions[$session->getId()->toString()] = $session;
    }

    public function managedPermission(string $name): Permission
    {
        return Permission::defineManaged(PermissionId::generate(), PermissionName::fromString($name), PermissionTier::SUPER_ADMIN_ONLY, $this->now);
    }

    public function grant(Permission ...$permissions): void
    {
        foreach ($permissions as $permission) {
            $this->permissions[$permission->getName()->toString()] = $permission;
        }

        $this->role = Role::defineManaged(
            $this->roleId,
            RoleName::fromString(Role::SUPER_ADMIN_NAME),
            array_map(static fn (Permission $grant) => $grant->getId(), $permissions),
            $this->now
        );
    }

    public function authenticate(User $user, RefreshSession $session): void
    {
        $this->identity = new AuthenticationContext($user->getId(), $session->getId(), $user->getAuthenticationVersion());
    }

    /** @return ResultSet<RefreshSession> */
    private function page(UserId $id, DateTimeImmutable $at, Pagination $pagination): ResultSet
    {
        $this->pageReads++;
        $sessions = array_values(array_filter(
            $this->sessions,
            static fn (RefreshSession $session): bool => $session->getUserId()->equals($id) && $session->isUsableAt($at)
        ));
        $page = ArrayList::of(RefreshSession::class);
        foreach (array_slice($sessions, ($pagination->page() - 1) * $pagination->perPage(), $pagination->perPage()) as $session) {
            $page->add($session);
        }

        return ResultSet::strict($pagination->page(), $pagination->perPage(), count($sessions), $page);
    }

    private function replace(RefreshSession $expected, RefreshSession $replacement): bool
    {
        $key = $expected->getId()->toString();
        if ($this->rejectReplacement || ($this->sessions[$key] ?? null) !== $expected) {
            return false;
        }

        $this->writes++;
        $this->sessions[$key] = $replacement;

        return true;
    }
}
