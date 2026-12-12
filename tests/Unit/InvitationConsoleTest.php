<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Console\BootstrapFirstAdminCommand;
use App\Adapter\Console\RecoverInvitationsCommand;
use App\Application\AccessControl\Bootstrap\BootstrapFirstAdmin;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Messaging\Command\AsynchronousCommandBus;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class InvitationConsoleTest extends TestCase
{
    public function test_bootstrap_needs_confirmation_before_touching_postgres_and_rejects_malformed_input(): void
    {
        $command = $this->bootstrap($this->createMock(Connection::class));
        $out = new BufferedOutput();
        self::assertSame(2, $command->run(new ArrayInput(['email' => 'unit@example.test']), $out));
        self::assertStringContainsString('confirmation', $out->fetch());
        self::assertSame(2, $command->run(new ArrayInput(['email' => 'invalid', '--confirm-bootstrap' => true]), $out));
        self::assertStringContainsString('valid mailbox', $out->fetch());
    }

    public function test_bootstrap_does_not_reserve_if_another_process_holds_the_lock(): void
    {
        $db = $this->bootstrapConnection();
        $db->expects(self::never())->method('select');
        $db->expects(self::never())->method('insert');
        $statement = self::createStub(PDOStatement::class);
        $statement->method('fetchColumn')->willReturn(0);
        $pdo = self::createMock(PDO::class);
        $pdo->expects(self::once())->method('query')->with(self::stringContains('pg_try_advisory_lock'))->willReturn($statement);
        $db->method('getPdo')->willReturn($pdo);
        $out = new BufferedOutput();

        self::assertSame(1, $this->bootstrap($db)->run(new ArrayInput(['email' => 'unit@example.test', '--confirm-bootstrap' => true]), $out));
        self::assertStringContainsString('is in progress', $out->fetch());
    }

    public function test_bootstrap_reserves_only_one_identity_even_when_package_state_is_unavailable(): void
    {
        $db = $this->bootstrapConnection();
        $statement = self::createStub(PDOStatement::class);
        $statement->method('fetchColumn')->willReturn(1);
        $pdo = self::createMock(PDO::class);
        $pdo->expects(self::exactly(4))->method('query')->willReturn($statement);
        $db->method('getPdo')->willReturn($pdo);
        $db->method('select')->willReturnOnConsecutiveCalls([], [(object) ['exists' => false]], [(object) ['user_id' => 'already-reserved', 'email' => 'unit@example.test']]);
        $db->expects(self::once())->method('insert')->with(self::stringContains('"access_first_admin"'), self::callback(static fn (array $values): bool => in_array('unit@example.test', $values, true)))->willReturn(true);
        $out = new BufferedOutput();
        $entry = $this->bootstrap($db);
        $input = ['email' => 'unit@example.test', '--confirm-bootstrap' => true];

        self::assertSame(1, $entry->run(new ArrayInput($input), $out));
        self::assertStringContainsString('uncertain', $out->fetch());
        self::assertSame(1, $entry->run(new ArrayInput($input), $out));
        self::assertStringContainsString('already exists', $out->fetch());
    }

    public function test_recovery_uses_one_clock_read_and_queues_only_exact_bounded_work(): void
    {
        $at = new DateTimeImmutable('2026-12-10T15:00:00.456789Z');
        $due = new DueCredentialDelivery('activation', ActivationDeliveryId::generate(), UserId::generate(), $at, 0, CredentialDeliveryStatus::PENDING);
        $expired = new ExpiredCredentialDelivery('activation', ActivationDeliveryId::generate(), UserId::generate(), null, $at, 0, CredentialDeliveryStatus::PENDING);
        $grants = self::createMock(ActivationGrantRepository::class);
        $grants->expects(self::once())->method('findExpired')->with($at, 20)->willReturn([$expired]);
        $grants->expects(self::once())->method('findDue')->with($at, 20)->willReturn([$due]);
        $queue = self::createMock(AsynchronousCommandBus::class);
        $commands = [];
        $queue->expects(self::exactly(2))->method('execute')->willReturnCallback(static function ($command) use (&$commands): void {
            $commands[] = $command;
        });
        $entry = $this->recovery($grants, $queue, $at);

        self::assertSame(0, $entry->run(new ArrayInput([]), new BufferedOutput()));
        self::assertInstanceOf(ExpireInvitationDelivery::class, $commands[0]);
        self::assertSame($expired->getDeliveryId(), $commands[0]->getActivationDeliveryId());
        self::assertInstanceOf(DeliverUserInvitation::class, $commands[1]);
        self::assertSame($due->getDeliveryId(), $commands[1]->getActivationDeliveryId());
    }

    public function test_recovery_handles_storage_loss_without_printing_storage_diagnostics(): void
    {
        $grants = self::createStub(ActivationGrantRepository::class);
        $grants->method('findExpired')->willThrowException(new RuntimeException('private storage diagnostics'));
        $queue = self::createMock(AsynchronousCommandBus::class);
        $queue->expects(self::never())->method('execute');
        $out = new BufferedOutput();
        $entry = $this->recovery($grants, $queue, new DateTimeImmutable());

        self::assertSame(1, $entry->run(new ArrayInput([]), $out));
        $diagnostic = $out->fetch();
        self::assertStringContainsString('inspect durable work', $diagnostic);
        self::assertStringNotContainsString('private storage diagnostics', $diagnostic);
    }

    public function test_non_postgres_bootstrap_and_non_console_recovery_fail_closed(): void
    {
        $out = new BufferedOutput();
        $input = new ArrayInput(['email' => 'unit@example.test', '--confirm-bootstrap' => true]);
        self::assertSame(1, $this->bootstrap(self::createStub(Connection::class))->run($input, $out));
        self::assertStringContainsString('dedicated PostgreSQL console session', $out->fetch());

        $web = self::createStub(Application::class);
        $web->method('runningInConsole')->willReturn(false);
        $entry = new RecoverInvitationsCommand();
        $entry->setLaravel($web);
        $grants = self::createMock(ActivationGrantRepository::class);
        $grants->expects(self::never())->method('findDue');
        self::assertSame(1, $entry->handle($grants, self::createStub(Clock::class), self::createStub(AsynchronousCommandBus::class)));
    }

    public function test_resume_acknowledges_only_matching_observed_commit_and_holds_when_unlock_is_uncertain(): void
    {
        $id = UserId::generate();
        $db = $this->bootstrapConnection();
        $db->method('select')->willReturn([(object) ['user_id' => $id->toString(), 'email' => 'unit@example.test']]);
        $db->expects(self::never())->method('insert');
        $statement = self::createStub(PDOStatement::class);
        $statement->method('fetchColumn')->willReturn(1);
        $pdo = self::createMock(PDO::class);
        $queries = 0;
        $pdo->expects(self::exactly(4))->method('query')->willReturnCallback(static function () use (&$queries, $statement): PDOStatement {
            if (++$queries === 4) {
                throw new RuntimeException('Sensitive storage error');
            }

            return $statement;
        });
        $db->method('getPdo')->willReturn($pdo);
        $out = new BufferedOutput();
        $entry = $this->bootstrap($db, $id);
        $input = ['email' => 'unit@example.test', '--confirm-bootstrap' => true, '--resume' => $id->toString()];

        self::assertSame(0, $entry->run(new ArrayInput($input), $out));
        self::assertStringContainsString('does not confirm email delivery', $out->fetch());
        self::assertSame(1, $entry->run(new ArrayInput($input), $out));
        $diagnostic = $out->fetch();
        self::assertStringContainsString('uncertain', $diagnostic);
        self::assertStringNotContainsString('Sensitive storage error', $diagnostic);
    }

    private function bootstrapConnection(): PostgresConnection
    {
        return $this->getMockBuilder(PostgresConnection::class)
            ->setConstructorArgs([null, 'unit-test', '', ['driver' => 'pgsql']])
            ->onlyMethods(['getPdo', 'select', 'insert'])->getMock();
    }

    private function bootstrap(Connection $db, ?UserId $verified = null): Command
    {
        $app = new Application();
        $users = self::createStub(UserRepository::class);
        $queries = self::createStub(QueryBus::class);
        if ($verified === null) {
            $users->method('hasRoleAssignment')->willThrowException(new RuntimeException('Database unavailable'));
            $queries->method('fetch')->willThrowException(new RuntimeException('Database unavailable'));
        } else {
            $at = new DateTimeImmutable();
            $user = User::invite($verified, EmailAddress::fromString('unit@example.test'), $at);
            $user->assignRole(RoleId::fromString(BootstrapFirstAdmin::ROLE_ID), $at);
            $users->method('getById')->willReturn($user);
            $users->method('hasRoleAssignment')->willReturn(true);
            $queries->method('fetch')->willReturn(new InvitationDeliveryStatusView(
                $verified,
                CredentialDeliveryStatus::PENDING,
                $at->modify('+7 days'),
                ActivationDeliveryId::generate(),
                ActivationOrigin::PRIVATE_INVITATION
            ));
        }
        $app->instance(UserRepository::class, $users);
        $app->instance(QueryBus::class, $queries);
        $app->instance(CommandBus::class, self::createStub(CommandBus::class));
        $app->instance(Connection::class, $db);

        $entry = new BootstrapFirstAdminCommand();
        $entry->setLaravel($app);

        return $entry;
    }

    private function recovery(ActivationGrantRepository $grants, AsynchronousCommandBus $queue, DateTimeImmutable $at): Command
    {
        $app = new Application();
        $clock = self::createMock(Clock::class);
        $clock->expects(self::once())->method('now')->willReturn($at);
        $app->instance(Clock::class, $clock);
        $app->instance(ActivationGrantRepository::class, $grants);
        $app->instance(AsynchronousCommandBus::class, $queue);

        $entry = new RecoverInvitationsCommand();
        $entry->setLaravel($app);

        return $entry;
    }
}
