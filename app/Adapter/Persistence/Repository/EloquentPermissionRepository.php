<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository;

use App\Adapter\Models\PermissionRecord;
use App\Adapter\Persistence\Postgres\StoredActivationGrant;
use App\Adapter\Persistence\Postgres\StoredPermission;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\Common\Domain\Repository\Pagination;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class EloquentPermissionRepository implements PermissionRepository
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
        $row = $this->records()->where('name', $name->toString())->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @param  list<PermissionId>  $ids
     *
     * @return list<Permission>
     */
    public function getByIds(array $ids): array
    {
        $records = $this->records();
        $records->getQuery()->whereIn('id', array_map(static fn (PermissionId $id): string => $id->toString(), $ids));

        return $records->get()->map(self::hydrate(...))->values()->all();
    }

    public function add(Permission $permission): void
    {
        $this->records()->insert(self::fields($permission));
    }

    public function getAll(Pagination $pagination): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function getManaged(): array
    {
        return $this->records()->where('managed', true)
            ->get()->map(self::hydrate(...))->values()->all();
    }

    public function hasFeatureReference(PermissionId $id): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function replace(Permission $expected, Permission $replacement): bool
    {
        $records = $this->records()->whereKey($expected->getId()->toString());
        $records->getQuery()->lockForUpdate();
        $row = $records->first();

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

    private static function hydrate(PermissionRecord $record): Permission
    {
        return StoredPermission::hydrate($record);
    }

    /** @return Builder<PermissionRecord> */
    private function records(): Builder
    {
        return new Builder($this->connection->query()->useWritePdo())->setModel(new PermissionRecord());
    }
}
