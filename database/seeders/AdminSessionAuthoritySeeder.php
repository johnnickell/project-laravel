<?php

declare(strict_types=1);

namespace Database\Seeders;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Illuminate\Database\Connection;
use Illuminate\Database\Seeder;

/**
 * Explicit, one-time setup; never run at boot or restore removed grants automatically.
 */
final class AdminSessionAuthoritySeeder extends Seeder
{
    public function run(Connection $connection): void
    {
        $connection->transaction(static function () use ($connection): void {
            $now = new DateTimeImmutable();
            $timestamp = $now->format('Y-m-d H:i:s.uP');
            $ids = [];
            foreach (['READ_SESSIONS', 'DELETE_SESSIONS'] as $name) {
                $permission = Permission::defineManaged(PermissionId::generate(), PermissionName::fromString($name), PermissionTier::SUPER_ADMIN_ONLY, $now);
                $ids[] = $permission->getId();
                $connection->table('access_permissions')->insert([
                    'id'         => $permission->getId()->toString(),
                    'name'       => $permission->getName()->toString(),
                    'managed'    => $permission->isManaged(),
                    'tier'       => $permission->getTier()->value,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp
                ]);
            }
            $role = Role::defineManaged(RoleId::generate(), RoleName::fromString(Role::SUPER_ADMIN_NAME), $ids, $now);
            [$incarnation, $revision] = explode(':', $role->getRevision()->toString());
            $connection->table('access_roles')->insert([
                'id'          => $role->getId()->toString(),
                'name'        => $role->getName()->toString(),
                'managed'     => $role->isManaged(),
                'incarnation' => $incarnation,
                'revision'    => (int) $revision,
                'created_at'  => $timestamp,
                'updated_at'  => $timestamp
            ]);
            foreach ($role->getPermissionIds() as $id) {
                $connection->table('access_role_permissions')->insert([
                    'role_id'       => $role->getId()->toString(),
                    'permission_id' => $id->toString()
                ]);
            }
        });
    }
}
