<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Console\BootstrapSuperAdminCommand;
use App\Adapter\Persistence\Repository\EloquentAgentRepository;
use App\Adapter\Providers\FirstAdminServiceProvider;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\ActivationCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\InvitationDeliveryCipher;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\RetryInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Agent\Agent;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentName;
use Fight\AccessControl\Domain\AccessControl\AgentCredentialOperation\Exception\AgentOperationRejectedException;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEligibility;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Command\BootstrapSuperAdmin;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Command\AsynchronousCommandBus;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Command\CommandHandler;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Exception\LookupException;
use Fight\Common\Domain\Messaging\Command\Command;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Laravel\Horizon\SupervisorCommandString;
use Laravel\Horizon\WorkerCommandString;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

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

    public function test_local_bootstrap_resolves_its_policy_and_reaches_the_installation_guard(): void
    {
        $app = new Application();
        new FirstAdminServiceProvider($app)->register();
        $app->instance('config', new Repository(['fight' => ['bootstrap' => [
            'system_id'     => SystemId::generate()->toString(),
            'fresh_install' => true
        ]]]));
        $app->instance(Connection::class, self::createStub(Connection::class));
        $app->instance(ActivationCredentialGenerator::class, self::createStub(ActivationCredentialGenerator::class));
        $app->instance(InvitationDeliveryCipher::class, self::createStub(InvitationDeliveryCipher::class));
        $app->instance(Clock::class, self::createStub(Clock::class));
        $app->instance(AsynchronousCommandBus::class, self::createStub(AsynchronousCommandBus::class));
        $unitOfWork = self::createStub(TransactionalUnitOfWork::class);
        $unitOfWork->method('commitTransactional')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $app->instance(TransactionalUnitOfWork::class, $unitOfWork);
        $evidence = self::createMock(BootstrapEvidenceRepository::class);
        $evidence->expects(self::once())->method('getEligibilityUnderGuard')->willReturn(BootstrapEligibility::OCCUPIED);
        $evidence->expects(self::never())->method('add');
        $app->instance(BootstrapEvidenceRepository::class, $evidence);
        $command = new BootstrapSuperAdminCommand();
        $command->setLaravel($app);
        $output = new BufferedOutput();

        self::assertSame(1, $command->run(new ArrayInput(['email' => 'fixture@example.test', '--confirm' => true]), $output));
        self::assertStringContainsString('Bootstrap refused', $output->fetch());
    }

    #[DataProvider('localCommands')]
    public function test_shared_worker_bus_has_no_bootstrap_routes(Command $command): void
    {
        $app = new Application();
        new FirstAdminServiceProvider($app)->register();
        $this->expectException(LookupException::class);

        $app->make(CommandBus::class)->execute($command);
    }

    public static function localCommands(): iterable
    {
        $system = SystemId::generate();
        $user = UserId::generate();
        $delivery = ActivationDeliveryId::generate();
        yield 'setup' => [new BootstrapSuperAdmin($system, $user, EmailAddress::fromString('fixture@example.test'))];
        yield 'retry' => [new RetryInvitationDelivery($system, $user, $delivery)];
        yield 'resend' => [new ResendInvitationDelivery($system, $user, $delivery)];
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
