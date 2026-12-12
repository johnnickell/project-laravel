<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use App\Application\AccessControl\Bootstrap\FirstAdminProgress;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Command\ReconcileManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyChangeAction;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Override;
use Throwable;

/**
 * Admits and serializes the one installation bootstrap at the trusted operator CLI.
 */
final class BootstrapFirstAdminCommand extends Command
{
    #[Override]
    protected $signature = 'access:bootstrap-first-admin {email} {--confirm-bootstrap} {--resume=}';
    #[Override]
    protected $description = 'Invite the first administrator from a trusted operator shell';

    public function handle(Connection $connection, CommandBus $commandBus, FirstAdminProgress $progress): int
    {
        if (! $this->laravel->runningInConsole() || ! $this->option('confirm-bootstrap')) {
            $this->error('Explicit operator confirmation is required.');

            return self::INVALID;
        }
        try {
            $email = EmailAddress::fromString((string) $this->argument('email'));
            $resume = $this->option('resume');
            $id = $resume === null ? UserId::generate() : UserId::fromString((string) $resume);
        } catch (Throwable) {
            $this->error('Specify a valid mailbox and, when resuming, the reserved user UUID.');

            return self::INVALID;
        }
        try {
            if ($connection->getDriverName() !== 'pgsql' || $connection->transactionLevel() !== 0) {
                $this->error('Bootstrap requires a dedicated PostgreSQL console session.');

                return self::FAILURE;
            }
            // Use the same backend across the independently committed package steps.
            $pdo = $connection->getPdo();
            if ((int) $pdo->query('select pg_try_advisory_lock(61835, 178)::int')->fetchColumn() !== 1) {
                $this->error('Another first-admin bootstrap is in progress.');

                return self::FAILURE;
            }
            try {
                $reservations = $connection->table('access_first_admin')->useWritePdo();
                $reservation = $reservations->first();
                if ($resume === null && $reservation === null && ! $connection->table('access_users')->useWritePdo()->exists()) {
                    $reservations->insert(['singleton' => true, 'user_id' => $id->toString(), 'email' => $email->canonical()]);
                } elseif (
                    $resume === null || $reservation === null || $reservation->user_id !== $id->toString()
                    || $reservation->email !== $email->canonical()
                ) {
                    $this->error('Bootstrap refused: an installation or reservation already exists, or the resume inputs do not match.');

                    return self::FAILURE;
                }
                $this->line('Bootstrap reservation: '.$id->toString());
                $state = $this->advanceReservation($commandBus, $progress, $id, $email);
            } finally {
                $pdo->query('select pg_advisory_unlock(61835, 178)');
            }
        } catch (Throwable) {
            $state = 'uncertain';
        }
        if ($state === 'committed') {
            $this->info('Invitation intent and administrator assignment committed. This does not confirm email delivery.');

            return self::SUCCESS;
        }
        $this->error('Bootstrap outcome: '.$state.'. Inspect committed state before retrying; never start a new invitation.');

        return self::FAILURE;
    }

    private function advanceReservation(
        CommandBus $commandBus,
        FirstAdminProgress $progress,
        UserId $id,
        EmailAddress $email
    ): string {
        $role = RoleId::fromString(FirstAdminProgress::ROLE_ID);
        $actor = SystemId::generate();
        try {
            if ($progress->administratorAssigned($role)) {
                return $progress->candidate($id)?->hasRole($role) === true && $progress->invited($id) ? 'committed' : 'refused';
            }
            $policy = FirstAdminProgress::policy($role);
            $progress->assertPolicy($policy, [ManagedPolicyChangeAction::CREATE, ManagedPolicyChangeAction::UNCHANGED]);
            $commandBus->execute(new ReconcileManagedPolicy($policy, $actor));
            $progress->assertPolicy($policy, [ManagedPolicyChangeAction::UNCHANGED]);
            if ($progress->candidate($id) === null) {
                $commandBus->execute(new InvitePendingUser($actor, $id, $email));
            }
            $user = $progress->candidate($id);
            if (
                $user === null || $user->getState() !== UserState::PENDING_ACTIVATION
                || $user->getEmail()->canonical() !== $email->canonical() || ! $progress->invited($id)
            ) {
                return 'refused';
            }
            if ($progress->administratorAssigned($role)) {
                return $user->hasRole($role) ? 'committed' : 'refused';
            }
            $commandBus->execute(new AssignRoleToUser($actor, $id, $role));
        } catch (Throwable) {
            // A package transaction can commit before dispatch reports a failure.
        }

        return $progress->inspect($id, $role);
    }
}
