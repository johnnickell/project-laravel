<?php

declare(strict_types=1);

namespace App\Adapter\Queue;

use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandHandler;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use RuntimeException;
use Throwable;

/**
 * Prevents private database and provider diagnostics from crossing the worker boundary.
 */
final readonly class PrivateInvitationDelivery implements CommandHandler
{
    public function __construct(private CommandHandler $handler)
    {
    }

    public static function commandRegistration(): string
    {
        throw new RuntimeException('Register the private handler with its specific packaged command.');
    }

    public function handle(CommandMessage $commandMessage): void
    {
        try {
            $this->handler->handle($commandMessage);
        } catch (StateConflict) {
            // Another worker or terminal work can legitimately win an advisory signal.
        } catch (Throwable) {
            throw new RuntimeException('Invitation worker failed; consult the safe delivery status.');
        }
    }
}
