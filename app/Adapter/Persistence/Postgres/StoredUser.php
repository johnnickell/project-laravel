<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Postgres;

use App\Adapter\Models\UserRecord;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Value\Internet\EmailAddress;

/** @internal Reconstitutes a complete snapshot through the package constructor. */
final class StoredUser extends User
{
    public static function hydrate(UserRecord $row): User
    {
        return new self(
            UserId::fromString($row->id),
            EmailAddress::fromString($row->email),
            UserState::from($row->state),
            new DateTimeImmutable($row->created_at),
            new DateTimeImmutable($row->updated_at),
            $row->password_hash === null ? null : PasswordHash::fromString($row->password_hash),
            $row->authentication_version,
            $row->authentication_authority_revision,
            array_map(RoleId::fromString(...), $row->role_ids),
            $row->authorization_assignment_revision,
            $row->pending_email === null ? null : EmailAddress::fromString($row->pending_email),
            $row->email_change_reservation_revision,
            $row->canonical_email_revision
        );
    }
}
