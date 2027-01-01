<?php

declare(strict_types=1);

namespace Tests\Unit;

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
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\HelpCommand;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class BootstrapConsoleTest extends TestCase
{
    private Application $app;
    private BufferedOutput $output;

    protected function setUp(): void
    {
        $this->app = new Application();
    }

    #[DataProvider('invalidNativeArguments')]
    public function test_malformed_native_input_does_not_print_the_address_or_trace(string $command, array $tokens): void
    {
        $commands = self::createMock(SynchronousCommandBus::class);
        $commands->expects(self::never())->method('execute');
        $this->replaceBootstrapBus($commands);
        $this->app->instance(AsynchronousCommandBus::class, self::createStub(AsynchronousCommandBus::class));
        $this->app->instance(QueryBus::class, self::createStub(QueryBus::class));
        $output = new BufferedOutput(OutputInterface::VERBOSITY_DEBUG);

        self::assertSame(2, $this->runCommand($command, new ArgvInput(['artisan', ...$tokens]), $output));
        self::assertSame("Invalid bootstrap arguments. Check the command help.\n", $output->fetch());
    }

    public static function invalidNativeArguments(): iterable
    {
        yield 'setup' => ['access:bootstrap:admin', ['fixture@example.test', '--unknown-private@example.test']];
        yield 'recovery' => ['access:bootstrap:invitation', ['not-a-user', '--unknown-private@example.test']];
    }

    public function test_silent_bootstrap_cannot_mutate_and_bad_inputs_are_safe(): void
    {
        $this->app->instance(QueryBus::class, self::createStub(QueryBus::class));
        $this->app->instance(AsynchronousCommandBus::class, self::createStub(AsynchronousCommandBus::class));
        $commands = self::createMock(SynchronousCommandBus::class);
        $commands->expects(self::never())->method('execute');
        $this->replaceBootstrapBus($commands);

        self::assertSame(2, $this->runCommand('access:bootstrap:admin', ['email' => 'invalid-secret', '--confirm' => true]));
        self::assertSame("Check the mailbox input.\n", $this->output->fetch());
        self::assertSame(2, $this->runCommand('access:bootstrap:admin', ['email' => 'fixture@example.test']));
        self::assertStringContainsString('confirmation', $this->output->fetch());
        self::assertSame(2, $this->runCommand('access:bootstrap:admin', ['email' => 'fixture@example.test', '--confirm' => true], new BufferedOutput(OutputInterface::VERBOSITY_SILENT)));
    }

    #[DataProvider('failures')]
    public function test_bootstrap_reports_safe_failure_and_retains_the_attempt_id(Throwable $failure, string $message): void
    {
        $this->app->instance(QueryBus::class, self::createStub(QueryBus::class));
        $commands = self::createMock(SynchronousCommandBus::class);
        $attempt = null;
        $commands->expects(self::once())->method('execute')->willReturnCallback(
            static function (BootstrapSuperAdmin $command) use ($failure, &$attempt): never {
                $attempt = $command;
                throw $failure;
            }
        );
        $queue = self::createMock(AsynchronousCommandBus::class);
        $queue->expects(self::never())->method('execute');
        $this->replaceBootstrapBus($commands);
        $this->app->instance(AsynchronousCommandBus::class, $queue);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);

        self::assertSame(1, $this->runCommand('access:bootstrap:admin', ['email' => 'fixture@example.test', '--confirm' => true], $output));
        $result = $output->fetch();
        self::assertInstanceOf(BootstrapSuperAdmin::class, $attempt);
        self::assertEquals(SystemId::generate(), $attempt->getSystemId());
        self::assertStringContainsString('Bootstrap User ID: '.$attempt->getUserId()->toString(), $result);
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
        $delivery = ActivationDeliveryId::generate();
        $commands = self::createMock(SynchronousCommandBus::class);
        $user = null;
        $commands->expects(self::once())->method('execute')->willReturnCallback(
            static function (BootstrapSuperAdmin $command) use (&$user): void {
                self::assertEquals(SystemId::generate(), $command->getSystemId());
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
        $wakeup = null;
        $queue->expects(self::once())->method('execute')->willReturnCallback(
            static function (DeliverUserInvitation $command) use (&$wakeup): never {
                $wakeup = $command;
                throw new RuntimeException('private raw diagnostics');
            }
        );
        $this->replaceBootstrapBus($commands);
        $this->app->instance(QueryBus::class, $queries);
        $this->app->instance(AsynchronousCommandBus::class, $queue);

        self::assertSame(0, $this->runCommand('access:bootstrap:admin', new ArgvInput(['artisan', 'fixture@example.test', '--confirm'])));
        $output = $this->output->fetch();
        self::assertEquals(new DeliverUserInvitation(SystemId::generate(), $user, $delivery), $wakeup);
        self::assertStringContainsString('Pending Super Admin prepared', $output);
        self::assertStringContainsString('Recovery will inspect committed work', $output);
        self::assertStringNotContainsString('private raw diagnostics', $output);
    }

    public function test_recovery_help_shows_inspection_and_both_positional_write_forms(): void
    {
        $help = new HelpCommand();
        $help->setCommand(new BootstrapInvitationCommand());
        $output = new BufferedOutput();

        self::assertSame(0, $help->run(new ArrayInput([]), $output));
        $text = $output->fetch();
        self::assertStringContainsString("access:bootstrap:invitation USER_ID\n", $text);
        self::assertStringContainsString('access:bootstrap:invitation USER_ID retry DELIVERY_ID --confirm', $text);
        self::assertStringContainsString('access:bootstrap:invitation USER_ID resend DELIVERY_ID --confirm', $text);
        self::assertStringNotContainsString('--delivery', $text);
    }

    public function test_recovery_inspection_and_retry_keep_the_same_user_and_generation(): void
    {
        $id = UserId::generate();
        $delivery = ActivationDeliveryId::generate();
        $queries = self::createMock(QueryBus::class);
        $queries->expects(self::exactly(6))->method('fetch')->willReturnCallback(static function (GetUserById | FindInvitationDeliveryStatus $query) use ($id, $delivery): mixed {
            self::assertEquals($id, $query->getUserId());
            $at = new DateTimeImmutable();

            return $query instanceof GetUserById ? new UserView($id, EmailAddress::fromString('fixture@example.test'), UserState::PENDING_ACTIVATION, [], $at, $at) : self::invitation($id, $delivery);
        });
        $commands = self::createMock(SynchronousCommandBus::class);
        $commands->expects(self::once())->method('execute')->with(new RetryInvitationDelivery(SystemId::generate(), $id, $delivery));
        $this->app->instance(QueryBus::class, $queries);
        $this->replaceBootstrapBus($commands);

        $input = ['artisan', $id->toString()];
        $command = 'access:bootstrap:invitation';
        self::assertSame(0, $this->runCommand($command, new ArgvInput($input)));
        $output = $this->output->fetch();
        self::assertStringContainsString($delivery->toString(), $output);
        self::assertStringNotContainsString('fixture@example.test', $output);
        self::assertSame(2, $this->runCommand($command, new ArgvInput([...$input, 'deliver'])));
        self::assertSame(2, $this->runCommand($command, new ArgvInput([...$input, '--confirm'])));
        self::assertSame(2, $this->runCommand($command, new ArgvInput([...$input, 'inspect', $delivery->toString()])));
        self::assertSame(2, $this->runCommand($command, new ArgvInput([...$input, 'retry', '--confirm'])));
        self::assertSame(2, $this->runCommand($command, new ArgvInput([...$input, 'retry', '', '--confirm'])));
        self::assertStringContainsString('the exact delivery ID', $this->output->fetch());
        self::assertSame(2, $this->runCommand($command, new ArgvInput([...$input, 'retry', $delivery->toString()])));
        self::assertSame(1, $this->runCommand($command, new ArgvInput([...$input, 'retry', ActivationDeliveryId::generate()->toString(), '--confirm'])));
        self::assertSame(0, $this->runCommand($command, new ArgvInput([...$input, 'retry', $delivery->toString(), '--confirm'])));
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

        self::assertSame(1, $this->runCommand('access:bootstrap:invitation', ['user' => 'not-a-user']));
        self::assertStringContainsString('Inspect the original User', $this->output->fetch());

        $input = ['user' => UserId::generate()->toString()];
        self::assertSame(2, $this->runCommand('access:bootstrap:invitation', $input, new BufferedOutput(OutputInterface::VERBOSITY_SILENT)));
        self::assertSame(1, $this->runCommand('access:bootstrap:invitation', $input));
        self::assertStringContainsString('Recovery refused', $this->output->fetch());
        self::assertSame(1, $this->runCommand('access:bootstrap:invitation', $input));
        $output = $this->output->fetch();
        self::assertStringContainsString('Inspect the original User', $output);
        self::assertStringNotContainsString('private raw diagnostics', $output);
    }

    public function test_bootstrap_dependency_failure_redacts_the_native_result(): void
    {
        $this->app->bind(QueryBus::class, static fn () => throw new RuntimeException('private raw diagnostics'));
        $this->replaceBootstrapBus(self::createStub(SynchronousCommandBus::class));

        self::assertSame(1, $this->runCommand('access:bootstrap:admin', ['email' => 'fixture@example.test', '--confirm' => true]));
        self::assertSame("Bootstrap did not return a confirmed result. Inspect the original User ID if shown.\n", $this->output->fetch());
    }

    private function runCommand(string $name, array | InputInterface $input, ?BufferedOutput $output = null): int
    {
        $command = match ($name) {
            'access:bootstrap:admin' => new BootstrapSuperAdminCommand(),
            'access:bootstrap:invitation' => new BootstrapInvitationCommand()
        };
        $command->setLaravel($this->app);
        $this->output = $output ?? new BufferedOutput();

        return $command->run(is_array($input) ? new ArrayInput($input) : $input, $this->output);
    }

    private function replaceBootstrapBus(SynchronousCommandBus $commands): void
    {
        $this->app->instance(SynchronousCommandBus::class, $commands);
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
