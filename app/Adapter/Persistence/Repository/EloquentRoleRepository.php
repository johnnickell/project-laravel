<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository;

use App\Adapter\Models\RoleRecord;
use App\Adapter\Persistence\Postgres\StoredActivationGrant;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\Common\Domain\Repository\Pagination;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class EloquentRoleRepository implements RoleRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function getById(RoleId $id): ?Role
    {
        return $this->getByIds([$id])[0] ?? null;
    }

    public function getByName(RoleName $name): ?Role
    {
        $row = $this->records()->where('name', $name->toString())->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @param  list<RoleId>  $ids
     *
     * @return list<Role>
     */
    public function getByIds(array $ids): array
    {
        $records = $this->records();
        $records->getQuery()->whereIn('id', array_map(static fn (RoleId $id): string => $id->toString(), $ids));

        return $records->get()->map(self::hydrate(...))->values()->all();
    }

    public function add(Role $role): void
    {
        [$incarnation, $revision] = explode(':', $role->getRevision()->toString());
        $id = $role->getId()->toString();
        $this->query()->insert([
            'id'          => $id,
            'name'        => $role->getName()->toString(),
            'managed'     => $role->isManaged(),
            'incarnation' => $incarnation,
            'revision'    => (int) $revision,
            'created_at'  => StoredActivationGrant::timestamp($role->getCreatedAt()),
            'updated_at'  => StoredActivationGrant::timestamp($role->getUpdatedAt())
        ]);
        foreach ($role->getPermissionIds() as $permission) {
            $this->connection->table('access_role_permissions')->insert([
                'role_id'       => $id,
                'permission_id' => $permission->toString()
            ]);
        }
    }

    public function getAll(Pagination $pagination): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function getManaged(): array
    {
        return $this->records()->where('managed', true)->get()->map(self::hydrate(...))->values()->all();
    }

    public function getContainingPermission(PermissionId $id): array
    {
        $assignments = $this->connection->table('access_role_permissions')->select('role_id')
            ->where('permission_id', $id->toString());

        $records = $this->records();
        $records->getQuery()->whereIn('id', $assignments)->orderBy('id');

        return $records->get()->map(self::hydrate(...))->all();
    }

    public function validatePermissionReference(PermissionId $permissionId): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function validateCustomPermissionGrant(Permission $expected): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    public function validateCurrent(Role $expected): bool
    {
        $records = $this->records()->whereKey($expected->getId()->toString());
        $records->getQuery()->lockForUpdate();
        $row = $records->first();

        return $row !== null && self::hydrate($row)->hasSameState($expected);
    }

    public function replace(Role $expected, Role $replacement): bool
    {
        // Initial bootstrap verifies existing definitions; it never edits installed policy.
        return $expected->hasSameState($replacement) && $this->validateCurrent($expected);
    }

    public function remove(Role $role): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
    }

    private static function hydrate(RoleRecord $row): Role
    {
        return Role::reconstitute(
            RoleId::fromString($row->id),
            RoleName::fromString($row->name),
            array_map(PermissionId::fromString(...), $row->permission_ids),
            $row->managed,
            new DateTimeImmutable($row->created_at),
            new DateTimeImmutable($row->updated_at),
            RoleRevision::fromString($row->incarnation.':'.$row->revision)
        );
    }

    /** @return Builder<RoleRecord> */
    private function records(): Builder
    {
        // Read role and permission membership from one authoritative statement snapshot.
        $records = $this->query();
        $records->getQuery()->select('access_roles.*')->selectRaw(
            'to_json(array(select permission_id from access_role_permissions where role_id = access_roles.id order by permission_id)) as permission_ids'
        );

        return $records;
    }

    /** @return Builder<RoleRecord> */
    private function query(): Builder
    {
        return new Builder($this->connection->query()->useWritePdo())->setModel(new RoleRecord());
    }
}
