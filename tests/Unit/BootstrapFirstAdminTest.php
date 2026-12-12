<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Console\BootstrapFirstAdminCommand;
use App\Application\AccessControl\Bootstrap\FirstAdminProgress;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Command\ReconcileManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPermissionPlanItem;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyChangeAction;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyPlan;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedRolePlanItem;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Query\PreviewManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class BootstrapFirstAdminTest extends TestCase
{
    public function test_resuming_committed_invitation_does_not_issue_a_second_one(): void
    {
        $id = UserId::generate();
        $email = EmailAddress::fromString('fixture@example.test');
        $user = User::invite($id, $email, new DateTimeImmutable('2026-11-01T12:00:00Z'));
        $users = self::createStub(UserRepository::class);
        $users->method('getById')->willReturn($user);
        $commands = self::createMock(CommandBus::class);
        $seen = [];
        $commands->expects(self::exactly(2))->method('execute')->willReturnCallback(static function ($command) use (&$seen, $user): void {
            $seen[] = $command::class;
            if ($command instanceof AssignRoleToUser) {
                $user->assignRole($command->getRoleId(), new DateTimeImmutable('2026-11-01T12:00:01Z'));
            }
        });

        $this->assertResume('committed', $commands, $this->queries($id), $users, $id, $email);
        self::assertSame([ReconcileManagedPolicy::class, AssignRoleToUser::class], $seen);
    }

    public function test_lost_publication_does_not_cause_blind_assignment_or_reissue(): void
    {
        $email = EmailAddress::fromString('fixture@example.test');
        $id = UserId::generate();
        $users = self::createStub(UserRepository::class);
        $commands = self::createMock(CommandBus::class);
        $commands->expects(self::exactly(2))->method('execute')->willReturnCallback(static function ($command) use ($id): void {
            if ($command instanceof InvitePendingUser) {
                self::assertTrue($command->getUserId()->equals($id));
                throw new RuntimeException('Lost post-commit acknowledgement.');
            }
            self::assertInstanceOf(ReconcileManagedPolicy::class, $command);
        });

        $this->assertResume('invitation_only', $commands, $this->queries($id), $users, $id, $email);
    }

    public function test_preexisting_assignment_refuses_another_identity_before_effects(): void
    {
        $users = self::createMock(UserRepository::class);
        $users->expects(self::once())->method('hasRoleAssignment')->with(RoleId::fromString(FirstAdminProgress::ROLE_ID))->willReturn(true);
        $bus = self::createMock(CommandBus::class);
        $bus->expects(self::never())->method('execute');
        $id = UserId::generate();

        $this->assertResume('refused', $bus, $this->queries($id), $users, $id, EmailAddress::fromString('other@example.test'));
    }

    public function test_existing_incomplete_or_unrelated_state_cannot_be_substituted_for_the_reserved_invitation(): void
    {
        $id = UserId::generate();
        $email = EmailAddress::fromString('unit@example.test');
        $users = self::createStub(UserRepository::class);
        $users->method('getById')->willReturn(User::invite($id, EmailAddress::fromString('other@example.test'), new DateTimeImmutable()));
        $commands = self::createMock(CommandBus::class);
        $commands->expects(self::once())->method('execute')->with(self::isInstanceOf(ReconcileManagedPolicy::class));

        $this->assertResume('refused', $commands, $this->queries($id), $users, $id, $email);
    }

    public function test_competing_assignment_between_policy_and_assignment_does_not_receive_another_grant(): void
    {
        $id = UserId::generate();
        $email = EmailAddress::fromString('unit@example.test');
        $users = self::createStub(UserRepository::class);
        $users->method('getById')->willReturn(User::invite($id, $email, new DateTimeImmutable()));
        $users->method('hasRoleAssignment')->willReturnOnConsecutiveCalls(false, true);
        $commands = self::createMock(CommandBus::class);
        $commands->expects(self::once())->method('execute')->with(self::isInstanceOf(ReconcileManagedPolicy::class));

        $this->assertResume('refused', $commands, $this->queries($id), $users, $id, $email);
    }

    public function test_an_incomplete_or_mutating_policy_plan_holds_before_invitation(): void
    {
        $mailbox = EmailAddress::fromString('unit@example.test');
        $id = UserId::generate();
        foreach ([false, true] as $complete) {
            $commands = self::createMock(CommandBus::class);
            $commands->expects(self::never())->method('execute');
            $query = $complete ? $this->queries($id, ManagedPolicyChangeAction::RECONCILE, false) : self::createStub(QueryBus::class);
            $this->assertResume('invitation_not_observed', $commands, $query, self::createStub(UserRepository::class), $id, $mailbox);
        }
    }

    private function assertResume(string $status, CommandBus $commands, QueryBus $query, UserRepository $users, UserId $id, EmailAddress $email): void
    {
        $statement = self::createStub(PDOStatement::class);
        $statement->method('fetchColumn')->willReturn(1);
        $pdo = self::createStub(PDO::class);
        $pdo->method('query')->willReturn($statement);
        $connection = $this->getMockBuilder(PostgresConnection::class)
            ->setConstructorArgs([$pdo, 'unit-test', '', ['driver' => 'pgsql']])
            ->onlyMethods(['select'])->getMock();
        $connection->method('select')->willReturn([(object) ['user_id' => $id->toString(), 'email' => $email->canonical()]]);
        $app = new Application();
        $app->instance(Connection::class, $connection);
        $app->instance(CommandBus::class, $commands);
        $app->instance(QueryBus::class, $query);
        $app->instance(UserRepository::class, $users);
        $entry = new BootstrapFirstAdminCommand();
        $entry->setLaravel($app);
        $output = new BufferedOutput();
        $input = new ArrayInput(['email' => $email->canonical(), '--confirm-bootstrap' => true, '--resume' => $id->toString()]);

        self::assertSame($status === 'committed' ? 0 : 1, $entry->run($input, $output));
        self::assertStringContainsString(
            $status === 'committed' ? 'Invitation intent and administrator assignment committed.' : 'Bootstrap outcome: '.$status.'.',
            $output->fetch()
        );
    }

    private function queries(UserId $id, ManagedPolicyChangeAction $action = ManagedPolicyChangeAction::UNCHANGED, bool $invited = true): QueryBus
    {
        $query = self::createStub(QueryBus::class);
        $query->method('fetch')->willReturnCallback(static fn ($request) => match ($request::class) {
            PreviewManagedPolicy::class => new ManagedPolicyPlan(
                array_map(static fn ($item) => new ManagedPermissionPlanItem($item, $action), $request->getPolicy()->getPermissions()),
                array_map(static fn ($item) => new ManagedRolePlanItem($item, $action), $request->getPolicy()->getRoles())
            ),
            FindInvitationDeliveryStatus::class => ! $invited ? null : new InvitationDeliveryStatusView(
                $id,
                CredentialDeliveryStatus::PENDING, new DateTimeImmutable('2026-11-08T12:00:00Z'),
                ActivationDeliveryId::generate(), ActivationOrigin::PRIVATE_INVITATION
            ),
            default => throw new RuntimeException('Unexpected query')
        });

        return $query;
    }
}
