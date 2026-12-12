<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\Common\Application\Messaging\Command\AsynchronousCommandBus;
use Illuminate\Console\Command;
use Override;
use Throwable;

/**
 * Resignals bounded eligible package work; PostgreSQL remains the source of truth.
 */
final class RecoverInvitationsCommand extends Command
{
    #[Override]
    protected $signature = 'access:recover-invitations';
    #[Override]
    protected $description = 'Queue due and expired invitation work from PostgreSQL';

    public function handle(ActivationGrantRepository $grants, Clock $clock, AsynchronousCommandBus $queue): int
    {
        if (! $this->laravel->runningInConsole()) {
            return self::FAILURE;
        }
        try {
            $actor = SystemId::generate();
            $at = $clock->now();
            foreach ($grants->findExpired($at, 20) as $work) {
                $queue->execute(new ExpireInvitationDelivery($actor, $work->getUserId(), $work->getDeliveryId(), $at));
            }
            foreach ($grants->findDue($at, 20) as $work) {
                $queue->execute(new DeliverUserInvitation($actor, $work->getUserId(), $work->getDeliveryId()));
            }
        } catch (Throwable) {
            $this->error('Invitation recovery was interrupted; the next pass will inspect durable work.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
