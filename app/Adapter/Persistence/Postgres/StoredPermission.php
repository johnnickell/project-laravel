<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Postgres;

use App\Adapter\Models\PermissionRecord;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;

/** @internal Reconstitutes a complete snapshot through the package constructor. */
final class StoredPermission extends Permission
{
    public static function hydrate(PermissionRecord $row): Permission
    {
        return new self(
            PermissionId::fromString($row->id),
            PermissionName::fromString($row->name),
            PermissionTier::from($row->tier),
            $row->managed,
            new DateTimeImmutable($row->created_at),
            new DateTimeImmutable($row->updated_at)
        );
    }
}
