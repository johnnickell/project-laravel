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
use Override;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Inspects the original User and recovers only an explicitly selected bootstrap generation.
 */
final class BootstrapInvitationCommand extends BootstrapCommand
{
    #[Override]
    protected $signature = 'access:bootstrap:invitation {user} {operation=inspect} {delivery?} {--confirm}';
    #[Override]
    protected $description = 'Inspect, retry or resend the original pending Super Admin invitation';
    #[Override]
    protected $help = <<<'HELP'
        Inspect current invitation state: %command.name% USER_ID
        Retry the current generation: %command.name% USER_ID retry DELIVERY_ID --confirm
        Replace a permanent failure: %command.name% USER_ID resend DELIVERY_ID --confirm
        HELP;

    /**
     * Inspects or recovers the original invitation at the selected generation
     */
    public function handle(QueryBus $queries, SynchronousCommandBus $commands): int
    {
        if ($this->output->isSilent()) {
            return self::INVALID;
        }
        $operation = $this->argument('operation');
        $delivery = $this->argument('delivery');
        $confirmed = $this->option('confirm');
        $valid = match ($operation) {
            'inspect'         => $delivery === null && ! $confirmed,
            'retry', 'resend' => $delivery !== null && $delivery !== '' && $confirmed,
            default           => false
        };
        if (! $this->laravel->runningInConsole() || ! $valid) {
            $this->output->writeln(
                'Use the User ID alone to inspect, or add retry or resend, the exact delivery ID, and --confirm.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::INVALID;
        }
        try {
            $userId = UserId::fromString((string) $this->argument('user'));
            $user = $queries->fetch(new GetUserById($userId));
            $invitation = $queries->fetch(new FindInvitationDeliveryStatus($userId));
            if (
                ! $user instanceof UserView
                || ! $invitation instanceof InvitationDeliveryStatusView || ! $invitation->isBootstrap()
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

            $expected = ActivationDeliveryId::fromString((string) $delivery);
            if ($user->getState() !== UserState::PENDING_ACTIVATION || ! $current->equals($expected)) {
                throw new StateConflict('The requested bootstrap invitation is no longer current and pending.');
            }

            $command = $operation === 'retry' ? RetryInvitationDelivery::class : ResendInvitationDelivery::class;
            $commands->execute(new $command(SystemId::generate(), $userId, $expected));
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
