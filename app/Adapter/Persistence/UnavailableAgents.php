<?php

declare(strict_types=1);

namespace App\Adapter\Persistence;

use Closure;
use Fight\AccessControl\Domain\AccessControl\Agent\Agent;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentCredentialId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentName;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\Common\Domain\Repository\Pagination;
use LogicException;
use SensitiveParameter;

/**
 * Fails closed if a managed policy operation needs Agent authority on this slice.
 */
final class UnavailableAgents implements AgentRepository
{
    public function getOperationContract(): never
    {
        self::unavailable();
    }

    public function getById(AgentId $id): never
    {
        self::unavailable();
    }

    public function getByCredentialId(AgentCredentialId $credentialId): never
    {
        self::unavailable();
    }

    public function getAll(Pagination $pagination): never
    {
        self::unavailable();
    }

    public function hasPermissionAssignment(PermissionId $permissionId): never
    {
        self::unavailable();
    }

    public function rename(AgentId $id, AgentName $name, Closure $now): never
    {
        self::unavailable();
    }

    public function replace(#[SensitiveParameter] Agent $expected, #[SensitiveParameter] Agent $replacement): never
    {
        self::unavailable();
    }

    public function validatePermissionAssignments(array $expectedPermissions): never
    {
        self::unavailable();
    }

    public function replacePermissionAssignments(#[SensitiveParameter] Agent $expected, #[SensitiveParameter] Agent $replacement): never
    {
        self::unavailable();
    }

    public function add(#[SensitiveParameter] Agent $agent): never
    {
        self::unavailable();
    }

    private static function unavailable(): never
    {
        throw new LogicException('Agent authority is not installed.');
    }
}
