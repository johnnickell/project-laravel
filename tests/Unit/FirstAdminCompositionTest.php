<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Persistence\Repository\EloquentAgentRepository;
use App\Adapter\Providers\FirstAdminServiceProvider;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\AdmittedSessionOperation;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Agent\Agent;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentName;
use Fight\AccessControl\Domain\AccessControl\AgentCredentialOperation\Exception\AgentOperationRejectedException;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Messaging\Command\AsynchronousCommandBus;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Command\CommandHandler;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Laravel\Horizon\SupervisorCommandString;
use Laravel\Horizon\WorkerCommandString;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\AdminSessionFixture;

final class FirstAdminCompositionTest extends TestCase
{
    public function test_bootstrap_dispatch_wires_reference_delivery_without_resolving_a_database(): void
    {
        $previous = Facade::getFacadeApplication();
        $app = new Application();
        Facade::setFacadeApplication($app);
        try {
            $provider = new FirstAdminServiceProvider($app);
            $provider->register();
            $provider->boot();
            $app->instance(AsynchronousCommandBus::class, self::createStub(AsynchronousCommandBus::class));
            $handler = self::createMock(CommandHandler::class);
            $handler->expects(self::once())->method('handle')->with(self::callback(
                static fn (CommandMessage $message): bool => $message->payload() instanceof DeliverUserInvitation
            ));
            $app->instance(DeliverUserInvitationHandler::class, $handler);
            $commands = $app->make(CommandBus::class);

            self::assertInstanceOf(QueryBus::class, $app->make(QueryBus::class));
            self::assertInstanceOf(EventDispatcher::class, $app->make(EventDispatcher::class));
            self::assertTrue($app->bound(DeliverUserInvitation::class));
            self::assertTrue($app->bound(ExpireInvitationDelivery::class));
            self::assertStringContainsString('scripts/artisan horizon:supervisor', SupervisorCommandString::$command);
            self::assertStringContainsString('scripts/artisan horizon:work', WorkerCommandString::$command);
            $commands->execute(new DeliverUserInvitation(
                SystemId::generate(),
                UserId::generate(),
                ActivationDeliveryId::generate()
            ));
        } finally {
            Facade::setFacadeApplication($previous);
            SupervisorCommandString::reset();
            WorkerCommandString::reset();
        }
    }

    public function test_configured_revoke_bus_refuses_an_unadmitted_command_before_business_logic(): void
    {
        $app = new Application();
        new FirstAdminServiceProvider($app)->register();
        $fixture = new AdminSessionFixture(self::createStub(...));
        $user = $fixture->user('caller');
        $current = $fixture->session($user);
        $target = $fixture->session($user);
        $handler = self::createMock(CommandHandler::class);
        $handler->expects(self::never())->method('handle');
        $app->scoped(AdmittedSessionOperation::class);
        $app->instance(AdminSessionAdmission::class, $fixture->admission);
        $app->instance(RevokeSessionHandler::class, $handler);

        $this->expectException(PermissionDenied::class);
        $app->make(AdmittedSessionOperation::class)->run(RevokeSession::class, $user->getId(), static function () use ($app, $user, $current, $target): void {
            $app->make(CommandBus::class)->execute(new RevokeSession($user->getId(), $current->getId(), $target->getId()));
        });
    }

    public function test_admitted_revocation_only_reaches_the_handler_once(): void
    {
        $app = new Application();
        new FirstAdminServiceProvider($app)->register();
        $fixture = new AdminSessionFixture(self::createStub(...));
        $actor = $fixture->user('admin', admin: true);
        $fixture->authenticate($actor, $fixture->session($actor));
        $fixture->grant($fixture->managedPermission(AdminSessionAdmission::REVOKE));
        $target = $fixture->user('target');
        $session = $fixture->session($target);
        $app->instance(AdminSessionAdmission::class, $fixture->admission);
        $handler = self::createMock(CommandHandler::class);
        $handler->expects(self::once())->method('handle')->with(self::callback(
            static fn (CommandMessage $message): bool => $message->payload()->getTargetSessionId()->equals($session->getId())
        ));
        $app->instance(RevokeSessionHandler::class, $handler);
        $commands = $app->make(CommandBus::class);

        $this->expectException(PermissionDenied::class);
        $fixture->admission->withRevocation(
            $target->getId(),
            $session->getId(),
            SessionRevocationReason::fromString('End old session'),
            static function (RevokeSession $command) use ($commands): void {
                $commands->execute($command);
                $commands->execute($command);
            }
        );
    }

    #[DataProvider('agentOperations')]
    public function test_agent_writes_fail_closed_without_an_operation_cohort(string $operation, array $arguments): void
    {
        $this->expectException(AgentOperationRejectedException::class);
        new EloquentAgentRepository(self::createStub(Connection::class))->$operation(...$arguments);
    }

    public static function agentOperations(): iterable
    {
        $id = AgentId::generate();
        yield ['getOperationContract', []];
        yield ['rename', [$id, AgentName::fromString('fixture'), static fn () => throw new LogicException('Unexpected mutation')]];
        yield ['validatePermissionAssignments', [[]]];
        $agent = new ReflectionClass(Agent::class)->newInstanceWithoutConstructor();
        yield ['replace', [$agent, $agent]];
        yield ['replacePermissionAssignments', [$agent, $agent]];
        yield ['add', [$agent]];
    }
}
