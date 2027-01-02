<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Console\BootstrapInvitationCommand;
use App\Adapter\Console\BootstrapSuperAdminCommand;
use App\Adapter\Persistence\Repository\PostgresBootstrapEvidenceRepository;
use App\Adapter\Providers\FirstAdminServiceProvider;
use App\Adapter\Queue\PrivateInvitationDelivery;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ExpireInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ResendInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\RetryInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\QueryHandler\FindInvitationDeliveryStatusHandler;
use Fight\AccessControl\Application\AccessControl\Bootstrap\CommandHandler\BootstrapSuperAdminHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\QueryHandler\PreviewManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\QueryHandler\ListActiveSessionsHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\AssignRoleToUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\InvitePendingUserHandler;
use Fight\AccessControl\Application\AccessControl\User\QueryHandler\GetUserByIdHandler;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Event\InvitationDeliveryRetryRequested;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Command\BootstrapSuperAdmin;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPermissionDefinition;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedRoleDefinition;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Messaging\Command\Sync\RoutingCommandBus;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Adapter\Messaging\Query\RoutingQueryBus;
use Fight\Common\Adapter\ServiceContainer\Laravel\MessagingServiceProvider;
use Fight\Common\Application\Messaging\Command\AsynchronousCommandBus;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Command\CommandHandler;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Messaging\Query\QueryHandler;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use Fight\Common\Domain\Messaging\Query\QueryMessage;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Laravel\Horizon\SupervisorCommandString;
use Laravel\Horizon\WorkerCommandString;
use PHPUnit\Framework\TestCase;

final class FirstAdminRegistrationTest extends TestCase
{
    public function test_registration_assigns_managed_permissions_to_super_admin_without_elevating_baseline_users(): void
    {
        $app = $this->application();
        $app->instance(Connection::class, self::createStub(Connection::class));
        self::assertInstanceOf(PostgresBootstrapEvidenceRepository::class, $app->make(BootstrapEvidenceRepository::class));

        $policy = $app->make(ManagedPolicy::class);
        $permissions = [];
        foreach ($policy->getPermissions() as $definition) {
            self::assertInstanceOf(ManagedPermissionDefinition::class, $definition);
            self::assertSame(
                $definition->getName()->toString() === 'INVITE_USERS' ? PermissionTier::ADMIN_SAFE : PermissionTier::SUPER_ADMIN_ONLY,
                $definition->getTier()
            );
            $permissions[$definition->getId()->toString()] = $definition->getName()->toString();
        }
        $names = static fn (array $ids): array => array_map(static fn (PermissionId $id): string => $permissions[$id->toString()], $ids);
        $roles = [];
        foreach ($policy->getRoles() as $definition) {
            self::assertInstanceOf(ManagedRoleDefinition::class, $definition);
            $roles[$definition->getName()->toString()] = $names($definition->getPermissionIds());
        }

        self::assertSame(['ROLE_USER' => [], 'ROLE_SUPER_ADMIN' => ['READ_SESSIONS', 'DELETE_SESSIONS', 'INVITE_USERS']], $roles);
        self::assertSame(['READ_SESSIONS', 'DELETE_SESSIONS', 'INVITE_USERS'], $names($policy->getReferencedPermissionIds()));
    }

    public function test_command_factory_registers_shared_handlers_without_bootstrap(): void
    {
        $app = $this->application();

        $bus = $app->make(SynchronousCommandBus::class);

        self::assertInstanceOf(RoutingCommandBus::class, $bus);
        self::assertSame($bus, $app->make(CommandBus::class));
        foreach (
            [InvitePendingUserHandler::class, AssignRoleToUserHandler::class, RevokeSessionHandler::class] as $handler
        ) {
            self::assertTrue($app->bound($handler));
        }
        self::assertFalse($app->bound(BootstrapSuperAdminHandler::class));
    }

    public function test_bootstrap_factory_registers_local_handlers_for_both_consoles(): void
    {
        $app = $this->application();
        $factory = $app->contextual[BootstrapSuperAdminCommand::class][SynchronousCommandBus::class];

        self::assertInstanceOf(RoutingCommandBus::class, $factory($app));
        self::assertSame($factory, $app->contextual[BootstrapInvitationCommand::class][SynchronousCommandBus::class]);
        foreach (
            [
                BootstrapSuperAdminHandler::class,
                RetryInvitationDeliveryHandler::class,
                ResendInvitationDeliveryHandler::class
            ] as $handler
        ) {
            self::assertTrue($app->bound($handler));
        }
        self::assertFalse($app->bound(InvitePendingUserHandler::class));
    }

    public function test_query_factory_registers_lookup_handlers_without_running_them(): void
    {
        $app = $this->application();

        $queries = $app->make(QueryBus::class);

        self::assertInstanceOf(RoutingQueryBus::class, $queries);
        self::assertSame($queries, $app->make(QueryBus::class));
        foreach (
            [
                PreviewManagedPolicyHandler::class,
                FindInvitationDeliveryStatusHandler::class,
                ListActiveSessionsHandler::class,
                GetUserByIdHandler::class
            ] as $handler
        ) {
            self::assertTrue($app->bound($handler));
        }
    }

    public function test_worker_factory_wraps_delivery_handlers(): void
    {
        $app = $this->application();
        $app->make(CommandBus::class);
        $app->instance(DeliverUserInvitationHandler::class, self::createStub(CommandHandler::class));
        $app->instance(ExpireInvitationDeliveryHandler::class, self::createStub(CommandHandler::class));

        self::assertInstanceOf(PrivateInvitationDelivery::class, $app->make(DeliverUserInvitation::class));
        self::assertInstanceOf(PrivateInvitationDelivery::class, $app->make(ExpireInvitationDelivery::class));
    }

    public function test_dispatcher_factory_resolves_the_queue_for_a_shared_dispatcher(): void
    {
        $app = $this->application();
        $app->singleton(AsynchronousCommandBus::class, static fn (): AsynchronousCommandBus => self::createStub(AsynchronousCommandBus::class));

        $dispatcher = $app->make(EventDispatcher::class);

        self::assertInstanceOf(SimpleEventDispatcher::class, $dispatcher);
        self::assertTrue($dispatcher->hasHandlers());
        self::assertTrue($app->resolved(AsynchronousCommandBus::class));
        self::assertSame($dispatcher, $app->make(EventDispatcher::class));
    }

    public function test_registered_wakeup_subscriber_dispatches_the_selected_delivery(): void
    {
        $app = $this->application();
        $delivery = ActivationDeliveryId::generate();
        $queue = self::createMock(AsynchronousCommandBus::class);
        $queue->expects(self::once())->method('execute')->with(self::callback(
            static fn (DeliverUserInvitation $command): bool => $command->getActivationDeliveryId()->equals($delivery)
        ));
        $app->instance(AsynchronousCommandBus::class, $queue);

        $app->make(EventDispatcher::class)->trigger(new InvitationDeliveryRetryRequested(SystemId::generate(), UserId::generate(), $delivery));
    }

    public function test_bootstrap_consoles_get_a_local_bus_that_dispatches_to_the_registered_handler(): void
    {
        $app = $this->application();
        $bootstrapBus = $app->contextual[BootstrapSuperAdminCommand::class][SynchronousCommandBus::class];
        self::assertSame($bootstrapBus, $app->contextual[BootstrapInvitationCommand::class][SynchronousCommandBus::class]);
        $command = new BootstrapSuperAdmin(SystemId::generate(), UserId::generate(), EmailAddress::fromString('member@example.test'));
        $bus = $bootstrapBus($app);
        $handler = self::createMock(CommandHandler::class);
        $handler->expects(self::once())->method('handle')->with(self::callback(
            static fn (CommandMessage $message): bool => $message->payload() === $command
        ));
        $app->instance(BootstrapSuperAdminHandler::class, $handler);

        $bus->execute($command);
    }

    public function test_query_factory_dispatches_user_queries_to_the_registered_handler(): void
    {
        $app = $this->application();
        $bus = $app->make(QueryBus::class);
        $query = new GetUserById(UserId::generate());
        $handler = self::createMock(QueryHandler::class);
        $handler->expects(self::once())->method('handle')->with(self::callback(
            static fn (QueryMessage $message): bool => $message->payload() === $query
        ))->willReturn('handler-result');
        $app->instance(GetUserByIdHandler::class, $handler);

        self::assertSame('handler-result', $bus->fetch($query));
    }

    public function test_boot_points_horizon_at_this_checkouts_artisan_entry(): void
    {
        $supervisor = SupervisorCommandString::$command;
        $worker = WorkerCommandString::$command;
        try {
            new FirstAdminServiceProvider(new Application())->boot();

            self::assertSame('exec @php scripts/artisan horizon:supervisor', SupervisorCommandString::$command);
            self::assertSame('exec @php scripts/artisan horizon:work', WorkerCommandString::$command);
        } finally {
            SupervisorCommandString::$command = $supervisor;
            WorkerCommandString::$command = $worker;
        }
    }

    private function application(): Application
    {
        $app = $this->getMockBuilder(Application::class)->onlyMethods(['register'])->getMock();
        $app->expects(self::once())->method('register')->with(MessagingServiceProvider::class);
        new FirstAdminServiceProvider($app)->register();

        return $app;
    }
}
