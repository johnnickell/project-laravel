<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl;

use Fight\AccessControl\Domain\AccessControl\RefreshSession\Event\RefreshSessionRevoked;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Domain\Messaging\Event\Event;

/** @internal Capture only the safe outcome; the handler's failure event contains its original command. */
final class RevocationEvents extends SimpleEventDispatcher
{
    private RefreshSessionRevoked $revoked;

    public function trigger(Event $event): void
    {
        if ($event instanceof RefreshSessionRevoked) {
            $this->revoked = $event;
        }
    }

    public function revoked(): RefreshSessionRevoked
    {
        return $this->revoked;
    }
}
