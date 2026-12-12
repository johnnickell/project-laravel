<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Postgres;

use App\Adapter\Models\RefreshSessionRecord;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;

/** @internal Reconstitutes a complete snapshot through the package constructor. */
final class StoredRefreshSession extends RefreshSession
{
    public static function hydrate(RefreshSessionRecord $row): RefreshSession
    {
        return new self(
            RefreshSessionId::fromString($row->id),
            UserId::fromString($row->user_id),
            $row->digest,
            $row->history,
            new DateTimeImmutable($row->created_at),
            new DateTimeImmutable($row->last_activity_at),
            $row->rotated_at === null ? null : new DateTimeImmutable($row->rotated_at),
            new DateTimeImmutable($row->idle_expires_at),
            new DateTimeImmutable($row->absolute_expires_at),
            $row->authentication_version,
            $row->remembered,
            $row->revision,
            $row->revoked
        );
    }
}
