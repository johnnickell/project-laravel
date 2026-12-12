<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Persistence\UnavailableAgents;
use App\Providers\FirstAdminServiceProvider;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Agent\Agent;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentCredentialId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentName;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Command\AsynchronousCommandBus;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Command\CommandHandler;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use Fight\Common\Domain\Repository\Pagination;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Laravel\Horizon\SupervisorCommandString;
use Laravel\Horizon\WorkerCommandString;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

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

    #[DataProvider('agentOperations')]
    public function test_agent_authority_cannot_be_used_or_silently_skipped(string $operation, array $arguments): void
    {
        $this->expectExceptionMessage('Agent authority is not installed.');
        new UnavailableAgents()->$operation(...$arguments);
    }

    public static function agentOperations(): iterable
    {
        $id = AgentId::generate();
        yield ['getOperationContract', []];
        yield ['getById', [$id]];
        yield ['getByCredentialId', [AgentCredentialId::generate()]];
        yield ['getAll', [new Pagination(1, 1)]];
        yield ['hasPermissionAssignment', [PermissionId::generate()]];
        yield ['rename', [$id, AgentName::fromString('fixture'), static fn () => throw new LogicException('Unexpected mutation')]];
        yield ['validatePermissionAssignments', [[]]];
        $agent = new ReflectionClass(Agent::class)->newInstanceWithoutConstructor();
        yield ['replace', [$agent, $agent]];
        yield ['replacePermissionAssignments', [$agent, $agent]];
        yield ['add', [$agent]];
    }
}
