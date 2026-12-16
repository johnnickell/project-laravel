<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Me;

use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalRole;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Illuminate\Http\JsonResponse;

final class CurrentPrincipalResponder
{
    public function respond(UserView $identity, AuthenticatedUserPrincipal $principal): JsonResponse
    {
        $roles = array_map(static fn (PrincipalRole $role): string => $role->getName()->toString(), $principal->getRoles());
        $permissions = array_map(static fn (PrincipalPermission $permission): string => $permission->getName()->toString(), $principal->getPermissions());
        sort($roles, SORT_STRING);
        sort($permissions, SORT_STRING);

        return new JsonResponse(['status' => 'success', 'data' => [
            'user_id'     => $identity->getUserId()->toString(),
            'email'       => $identity->getEmail()->toString(),
            'roles'       => $roles,
            'permissions' => $permissions
        ]]);
    }
}
