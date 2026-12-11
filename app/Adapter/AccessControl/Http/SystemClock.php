<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl\Http;

use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;

/**
 * Supplies current UTC time for token and package session checks
 */
final class SystemClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
