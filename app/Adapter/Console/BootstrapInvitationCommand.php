<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\RetryInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Illuminate\Contracts\Config\Repository;
use Override;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Inspects the original User and recovers only an explicitly selected bootstrap generation.
 */
final class BootstrapInvitationCommand extends BootstrapCommand
{
    #[Override]
    protected $signature = 'access:bootstrap:invitation {user} {operation=inspect} {--delivery=} {--confirm}';
    #[Override]
    protected $description = 'Inspect, retry or resend the original pending Super Admin invitation';

    /**
     * Inspects or recovers the original invitation at the selected generation
     */
    public function handle(Repository $config, QueryBus $queries, SynchronousCommandBus $commands): int
    {
        if ($this->output->isSilent()) {
            return self::INVALID;
        }
        $operation = $this->argument('operation');
        if (
            ! $this->laravel->runningInConsole() || ! in_array($operation, ['inspect', 'retry', 'resend'], true)
            || ($operation !== 'inspect' && (! $this->option('confirm') || $this->option('delivery') === null))
        ) {
            $this->output->writeln(
                'Use inspect, or confirm retry or resend with the exact delivery ID.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::INVALID;
        }
        try {
            $userId = UserId::fromString((string) $this->argument('user'));
            $user = $queries->fetch(new GetUserById($userId));
            $invitation = $queries->fetch(new FindInvitationDeliveryStatus($userId));
            if (
                ! $user instanceof UserView || ! $user->getUserId()->equals($userId)
                || ! $invitation instanceof InvitationDeliveryStatusView || ! $invitation->isBootstrap()
                || ! $invitation->getUserId()->equals($userId)
            ) {
                throw new StateConflict('The recorded state does not match a bootstrap invitation.');
            }

            $current = $invitation->getActivationDeliveryId();
            if ($operation === 'inspect') {
                $this->output->writeln([
                    'Bootstrap User ID: '.$userId->toString(),
                    'User state: '.$user->getState()->value,
                    'Delivery ID: '.$current->toString(),
                    'Delivery status: '.$invitation->getStatus()->value,
                    'Expires: '.$invitation->getExpiresAt()->format(DATE_ATOM)
                ], OutputInterface::VERBOSITY_QUIET);

                return self::SUCCESS;
            }

            $expected = ActivationDeliveryId::fromString((string) $this->option('delivery'));
            if ($user->getState() !== UserState::PENDING_ACTIVATION || ! $current->equals($expected)) {
                throw new StateConflict('The requested bootstrap invitation is no longer current and pending.');
            }

            $systemId = SystemId::fromString((string) $config->get('fight.bootstrap.system_id'));
            $command = $operation === 'retry' ? RetryInvitationDelivery::class : ResendInvitationDelivery::class;
            $commands->execute(new $command($systemId, $userId, $expected));
        } catch (StateConflict) {
            $this->output->writeln(
                'Recovery refused. Inspect the original User and exact invitation.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::FAILURE;
        } catch (Throwable) {
            $this->output->writeln(
                'Recovery was not confirmed. Inspect the original User before repeating any operation.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::FAILURE;
        }

        $this->output->writeln(
            'Recovery accepted. Inspect current invitation status for the same User ID.',
            OutputInterface::VERBOSITY_QUIET
        );

        return self::SUCCESS;
    }
}
