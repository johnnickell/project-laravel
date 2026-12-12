<?php

declare(strict_types=1);

namespace App\Application\AccessControl\Admission\RefreshSession;

use Closure;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\Common\Application\Messaging\Command\CommandHandler;
use Fight\Common\Domain\Messaging\Command\CommandMessage;

/**
 * Checks host admission before forwarding the original envelope to the package.
 */
final readonly class RequireAdminRevocationAdmission implements CommandHandler
{
    /** @param Closure(): CommandHandler $handler */
    public function __construct(
        private AdminSessionAdmission $admission,
        private AdmittedSessionOperation $operation,
        private Closure $handler
    ) {
    }

    public static function commandRegistration(): string
    {
        return RevokeSession::class;
    }

    public function handle(CommandMessage $commandMessage): void
    {
        /** @var RevokeSession $command */
        $command = $commandMessage->payload();
        $this->admission->consumeRevocation($command);
        $this->operation->run(RevokeSession::class, $command->getActorId(), fn () => ($this->handler)()->handle($commandMessage));
    }
}
