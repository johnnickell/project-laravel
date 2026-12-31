<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Command\BootstrapSuperAdmin;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\AsynchronousCommandBus;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Contracts\Config\Repository;
use Override;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Prepares one pending Super Admin from a confirmed local operator shell.
 */
final class BootstrapSuperAdminCommand extends BootstrapCommand
{
    #[Override]
    protected $signature = 'access:bootstrap:admin {email} {--confirm : Confirm the bootstrap operation}';
    #[Override]
    protected $description = 'Prepare the first pending Super Admin from a trusted operator shell';

    /**
     * Prepares the pending administrator and wakes delivery after commit
     */
    public function handle(
        Repository $config,
        SynchronousCommandBus $commands,
        QueryBus $queries,
        AsynchronousCommandBus $queue
    ): int {
        if ($this->output->isSilent()) {
            return self::INVALID;
        }
        if (! $this->laravel->runningInConsole() || ! $this->option('confirm')) {
            $this->output->writeln(
                'Explicit local operator confirmation is required.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::INVALID;
        }
        if ($config->get('fight.bootstrap.fresh_install') !== true) {
            $this->output->writeln('Bootstrap refused. Fresh installation provisioning is required.', OutputInterface::VERBOSITY_QUIET);

            return self::FAILURE;
        }

        try {
            $address = EmailAddress::fromString((string) $this->argument('email'));
            $systemId = SystemId::fromString((string) $config->get('fight.bootstrap.system_id'));
            $userId = UserId::generate();
        } catch (Throwable) {
            $this->output->writeln(
                'Check the mailbox input and configured bootstrap System ID.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::INVALID;
        }

        $this->output->writeln('Bootstrap User ID: '.$userId->toString(), OutputInterface::VERBOSITY_QUIET);
        try {
            $commands->execute(new BootstrapSuperAdmin($systemId, $userId, $address));
        } catch (StateConflict) {
            $this->output->writeln(
                'Bootstrap refused. Check installation eligibility and managed policy.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::FAILURE;
        } catch (Throwable) {
            $this->output->writeln(
                'Bootstrap did not return a confirmed result. Inspect this User ID before retrying.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::FAILURE;
        }

        $this->output->writeln('Pending Super Admin prepared.', OutputInterface::VERBOSITY_QUIET);
        try {
            $invitation = $queries->fetch(new FindInvitationDeliveryStatus($userId));
            if ($invitation instanceof InvitationDeliveryStatusView && $invitation->isBootstrap()) {
                $queue->execute(new DeliverUserInvitation($systemId, $userId, $invitation->getActivationDeliveryId()));
            }
        } catch (Throwable) {
            $this->output->writeln(
                'The delivery wakeup was interrupted. Recovery will inspect committed work.',
                OutputInterface::VERBOSITY_QUIET
            );
        }

        return self::SUCCESS;
    }
}
