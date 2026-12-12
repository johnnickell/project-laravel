<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Postgres;

use App\Adapter\Models\PermissionRecord;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\Common\Domain\Repository\Pagination;
use Illuminate\Database\Connection;
use LogicException;
use stdClass;

final readonly class PostgresPermissions implements PermissionRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function getById(PermissionId $id): ?Permission
    {
        return $this->getByIds([$id])[0] ?? null;
    }

    public function getByName(PermissionName $name): ?Permission
    {
        $row = $this->connection->table('access_permissions')->useWritePdo()->where('name', $name->toString())->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @param  list<PermissionId>  $ids
     *
     * @return list<Permission>
     */
    public function getByIds(array $ids): array
    {
        return $this->connection->table('access_permissions')->useWritePdo()
            ->whereIn('id', array_map(static fn (PermissionId $id): string => $id->toString(), $ids))
            ->get()->map(self::hydrate(...))->values()->all();
    }

    public function add(Permission $permission): void
    {
        $this->connection->table('access_permissions')->insert(self::fields($permission));
    }

    public function getAll(Pagination $pagination): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function getManaged(): array
    {
        return $this->connection->table('access_permissions')->useWritePdo()->where('managed', true)
            ->get()->map(self::hydrate(...))->values()->all();
    }

    public function hasFeatureReference(PermissionId $id): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replace(Permission $expected, Permission $replacement): bool
    {
        $row = $this->connection->table('access_permissions')->where('id', $expected->getId()->toString())
            ->lockForUpdate()->first();

        // Initial bootstrap verifies existing definitions; it never edits installed policy.
        return $row !== null && self::fields(self::hydrate($row)) === self::fields($expected)
            && self::fields($expected) === self::fields($replacement);
    }

    public function remove(Permission $permission): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    /** @return array<string, string|bool|null> */
    private static function fields(Permission $permission): array
    {
        return [
            'id'         => $permission->getId()->toString(),
            'name'       => $permission->getName()->toString(),
            'tier'       => $permission->getTier()->value,
            'managed'    => $permission->isManaged(),
            'created_at' => StoredActivationGrant::timestamp($permission->getCreatedAt()),
            'updated_at' => StoredActivationGrant::timestamp($permission->getUpdatedAt())
        ];
    }

    private static function hydrate(stdClass $row): Permission
    {
        return StoredPermission::hydrate(new PermissionRecord()->setRawAttributes((array) $row));
    }
}
