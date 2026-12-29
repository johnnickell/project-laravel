<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Adapter\Console\BootstrapInvitationCommand;
use App\Adapter\Console\BootstrapSuperAdminCommand;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\RetryInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Command\BootstrapSuperAdmin;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\AsynchronousCommandBus;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Exception\LookupException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\TestCase;
use Throwable;

final class BootstrapConsoleTest extends TestCase
{
    public function test_silent_bootstrap_cannot_mutate_and_bad_inputs_are_safe(): void
    {
        $configuredSystem = SystemId::generate()->toString();
        $this->app['config']->set('fight.bootstrap.system_id', $configuredSystem);
        $commands = self::createMock(SynchronousCommandBus::class);
        $commands->expects(self::never())->method('execute');
        $this->replaceBootstrapBus($commands);

        self::assertSame(2, Artisan::call('access:bootstrap:admin', ['email' => 'invalid-secret', '--confirm' => true]));
        self::assertStringContainsString('Check the mailbox input', Artisan::output());
        self::assertStringNotContainsString('invalid-secret', Artisan::output());
        self::assertSame(2, Artisan::call('access:bootstrap:admin', ['email' => 'fixture@example.test', '--confirm' => true], new BufferedOutput(OutputInterface::VERBOSITY_SILENT)));
    }

    #[DataProvider('failures')]
    public function test_bootstrap_reports_safe_failure_and_retains_the_attempt_id(Throwable $failure, string $message): void
    {
        $system = SystemId::generate();
        $this->app['config']->set('fight.bootstrap.system_id', $system->toString());
        $commands = self::createMock(SynchronousCommandBus::class);
        $id = null;
        $commands->expects(self::once())->method('execute')->willReturnCallback(
            static function (BootstrapSuperAdmin $command) use ($system, $failure, &$id): never {
                self::assertEquals($system, $command->getSystemId());
                $id = $command->getUserId()->toString();
                throw $failure;
            }
        );
        $queue = self::createMock(AsynchronousCommandBus::class);
        $queue->expects(self::never())->method('execute');
        $this->replaceBootstrapBus($commands);
        $this->app->instance(AsynchronousCommandBus::class, $queue);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);

        self::assertSame(1, Artisan::call('access:bootstrap:admin', ['email' => 'fixture@example.test', '--confirm' => true], $output));
        $result = $output->fetch();
        self::assertStringContainsString('Bootstrap User ID: '.$id, $result);
        self::assertStringContainsString($message, $result);
        self::assertStringNotContainsString('fixture@example.test', $result);
        self::assertStringNotContainsString('private raw diagnostics', $result);
    }

    public static function failures(): iterable
    {
        yield 'eligibility' => [new StateConflict('private raw diagnostics'), 'Bootstrap refused'];
        yield 'uncertain' => [new RuntimeException('private raw diagnostics'), 'Inspect this User ID'];
    }

    public function test_confirmed_setup_reports_pending_even_when_the_exact_delivery_wakeup_fails(): void
    {
        $system = SystemId::generate();
        $delivery = ActivationDeliveryId::generate();
        $this->app['config']->set('fight.bootstrap.system_id', $system->toString());
        $commands = self::createMock(SynchronousCommandBus::class);
        $user = null;
        $commands->expects(self::once())->method('execute')->willReturnCallback(
            static function (BootstrapSuperAdmin $command) use (&$user): void {
                $user = $command->getUserId();
            }
        );
        $queries = self::createMock(QueryBus::class);
        $queries->expects(self::once())->method('fetch')->willReturnCallback(
            static function (FindInvitationDeliveryStatus $query) use (&$user, $delivery): InvitationDeliveryStatusView {
                self::assertEquals($user, $query->getUserId());

                return self::invitation($user, $delivery);
            }
        );
        $queue = self::createMock(AsynchronousCommandBus::class);
        $queue->expects(self::once())->method('execute')->willReturnCallback(
            static function (DeliverUserInvitation $command) use (&$user, $system, $delivery): never {
                self::assertEquals(new DeliverUserInvitation($system, $user, $delivery), $command);
                throw new RuntimeException('private raw diagnostics');
            }
        );
        $this->replaceBootstrapBus($commands);
        $this->app->instance(QueryBus::class, $queries);
        $this->app->instance(AsynchronousCommandBus::class, $queue);

        self::assertSame(0, Artisan::call('access:bootstrap:admin', ['email' => 'fixture@example.test', '--confirm' => true]));
        $output = Artisan::output();
        self::assertStringContainsString('Pending Super Admin prepared', $output);
        self::assertStringContainsString('Recovery will inspect committed work', $output);
        self::assertStringNotContainsString('private raw diagnostics', $output);
    }

    public function test_recovery_inspection_and_retry_keep_the_same_user_and_generation(): void
    {
        $system = SystemId::generate();
        $id = UserId::generate();
        $delivery = ActivationDeliveryId::generate();
        $this->app['config']->set('fight.bootstrap.system_id', $system->toString());
        $queries = self::createStub(QueryBus::class);
        $queries->method('fetch')->willReturnCallback(static function (GetUserById | FindInvitationDeliveryStatus $query) use ($id, $delivery): mixed {
            self::assertEquals($id, $query->getUserId());
            $at = new DateTimeImmutable();

            return $query instanceof GetUserById ? new UserView($id, EmailAddress::fromString('fixture@example.test'), UserState::PENDING_ACTIVATION, [], $at, $at) : self::invitation($id, $delivery);
        });
        $commands = self::createMock(SynchronousCommandBus::class);
        $commands->expects(self::once())->method('execute')->with(new RetryInvitationDelivery($system, $id, $delivery));
        $this->app->instance(QueryBus::class, $queries);
        $this->replaceBootstrapBus($commands);

        $input = ['user' => $id->toString()];
        self::assertSame(0, Artisan::call('access:bootstrap:invitation', $input));
        $output = Artisan::output();
        self::assertStringContainsString($delivery->toString(), $output);
        self::assertStringNotContainsString('fixture@example.test', $output);
        self::assertSame(2, Artisan::call('access:bootstrap:invitation', $input + ['operation' => 'retry']));
        $retry = $input + ['operation' => 'retry', '--confirm' => true];
        self::assertSame(1, Artisan::call('access:bootstrap:invitation', $retry + ['--delivery' => ActivationDeliveryId::generate()->toString()]));
        self::assertSame(0, Artisan::call('access:bootstrap:invitation', $retry + ['--delivery' => $delivery->toString()]));
    }

    public function test_the_shared_worker_bus_has_no_bootstrap_route(): void
    {
        $this->expectException(LookupException::class);
        $this->app->make(SynchronousCommandBus::class)->execute(new BootstrapSuperAdmin(
            SystemId::generate(),
            UserId::generate(),
            EmailAddress::fromString('fixture@example.test')
        ));
    }

    public function test_recovery_refuses_an_unobserved_user_and_keeps_read_errors_private(): void
    {
        $queries = self::createStub(QueryBus::class);
        $reads = 0;
        $queries->method('fetch')->willReturnCallback(static function () use (&$reads): mixed {
            if (++$reads > 2) {
                throw new RuntimeException('private raw diagnostics');
            }

            return null;
        });
        $this->app->instance(QueryBus::class, $queries);
        $commands = self::createMock(SynchronousCommandBus::class);
        $commands->expects(self::never())->method('execute');
        $this->replaceBootstrapBus($commands);

        $input = ['user' => UserId::generate()->toString()];
        self::assertSame(2, Artisan::call('access:bootstrap:invitation', $input, new BufferedOutput(OutputInterface::VERBOSITY_SILENT)));
        self::assertSame(1, Artisan::call('access:bootstrap:invitation', $input));
        self::assertStringContainsString('Recovery refused', Artisan::output());
        self::assertSame(1, Artisan::call('access:bootstrap:invitation', $input));
        $output = Artisan::output();
        self::assertStringContainsString('Inspect the original User', $output);
        self::assertStringNotContainsString('private raw diagnostics', $output);
    }

    private function replaceBootstrapBus(SynchronousCommandBus $commands): void
    {
        $this->app->when([BootstrapSuperAdminCommand::class, BootstrapInvitationCommand::class])
            ->needs(SynchronousCommandBus::class)->give(static fn (): SynchronousCommandBus => $commands);
    }

    private static function invitation(UserId $user, ActivationDeliveryId $delivery): InvitationDeliveryStatusView
    {
        return new InvitationDeliveryStatusView(
            $user,
            CredentialDeliveryStatus::RETRY_PENDING,
            new DateTimeImmutable('+7 days'),
            $delivery,
            ActivationOrigin::PRIVATE_INVITATION,
            true
        );
    }
}
