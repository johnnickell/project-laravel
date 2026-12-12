<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Postgres;

use App\Adapter\Models\RoleRecord;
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
use Illuminate\Database\Query\Builder;
use LogicException;
use stdClass;

final readonly class PostgresRoles implements RoleRepository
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
        return $this->records()->whereIn('id', array_map(static fn (RoleId $id): string => $id->toString(), $ids))
            ->get()->map(self::hydrate(...))->values()->all();
    }

    public function add(Role $role): void
    {
        [$incarnation, $revision] = explode(':', $role->getRevision()->toString());
        $id = $role->getId()->toString();
        $this->connection->table('access_roles')->insert([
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

    public function getContainingPermission(PermissionId $id): never
    {
        throw new LogicException('Operation is not supported by admin session authority.');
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
        $row = $this->records()->where('r.id', $expected->getId()->toString())->lockForUpdate()->first();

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

    private static function hydrate(stdClass $data): Role
    {
        $row = new RoleRecord()->setRawAttributes((array) $data);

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

    private function records(): Builder
    {
        return $this->connection->table('access_roles as r')->useWritePdo()->select('r.*')->selectRaw(
            'to_json(array(select permission_id from access_role_permissions where role_id = r.id order by permission_id)) as permission_ids'
        );
    }
}
