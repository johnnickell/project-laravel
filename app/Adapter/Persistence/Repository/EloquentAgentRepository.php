<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository;

use App\Adapter\Models\AgentPermissionAssignmentRecord;
use App\Adapter\Models\AgentRecord;
use Closure;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Agent\Agent;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentCredentialId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentName;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentRepository;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentState;
use Fight\AccessControl\Domain\AccessControl\AgentCredentialOperation\AgentOperationFailure;
use Fight\AccessControl\Domain\AccessControl\AgentCredentialOperation\Exception\AgentOperationRejectedException;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use SensitiveParameter;

/**
 * Reads stored policy references. No Agent writer or credential-operation cohort is installed.
 */
final readonly class EloquentAgentRepository implements AgentRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function getById(AgentId $id): ?Agent
    {
        $record = $this->records()->whereKey($id->toString())->first();

        return $record === null ? null : self::hydrate($record);
    }

    public function getByCredentialId(AgentCredentialId $credentialId): ?Agent
    {
        $record = $this->records()->where('credential_id', $credentialId->toString())->first();

        return $record === null ? null : self::hydrate($record);
    }

    /** @return ResultSet<Agent> */
    public function getAll(Pagination $pagination): ResultSet
    {
        $records = $this->records();
        $records->getQuery()->orderBy('id');
        $page = $records->paginate($pagination->perPage(), page: $pagination->page());
        $agents = ArrayList::of(Agent::class);
        foreach ($page->items() as $record) {
            $agents->add(self::hydrate($record));
        }

        return ResultSet::strict($pagination->page(), $pagination->perPage(), $page->total(), $agents);
    }

    public function hasPermissionAssignment(PermissionId $permissionId): bool
    {
        return new Builder($this->connection->query()->useWritePdo())->setModel(new AgentPermissionAssignmentRecord())
            ->where('permission_id', $permissionId->toString())->exists();
    }

    public function getOperationContract(): never
    {
        throw new AgentOperationRejectedException(AgentOperationFailure::UNAVAILABLE);
    }

    public function rename(AgentId $id, AgentName $name, Closure $now): never
    {
        $this->getOperationContract();
    }

    public function replace(#[SensitiveParameter] Agent $expected, #[SensitiveParameter] Agent $replacement): never
    {
        $this->getOperationContract();
    }

    public function validatePermissionAssignments(array $expectedPermissions): never
    {
        $this->getOperationContract();
    }

    public function replacePermissionAssignments(#[SensitiveParameter] Agent $expected, #[SensitiveParameter] Agent $replacement): never
    {
        $this->getOperationContract();
    }

    public function add(#[SensitiveParameter] Agent $agent): never
    {
        $this->getOperationContract();
    }

    private static function hydrate(#[SensitiveParameter] AgentRecord $record): Agent
    {
        return Agent::reconstitute(
            AgentId::fromString($record->id),
            AgentName::fromString($record->name),
            AgentState::from($record->state),
            AgentCredentialId::fromString($record->credential_id),
            $record->credential_revision,
            $record->credential_envelope,
            array_map(PermissionId::fromString(...), $record->permission_ids),
            $record->permission_assignment_revision,
            new DateTimeImmutable($record->created_at),
            new DateTimeImmutable($record->updated_at)
        );
    }

    /** @return Builder<AgentRecord> */
    private function records(): Builder
    {
        // Agent state and direct assignments must agree with the same read snapshot.
        $records = new Builder($this->connection->query()->useWritePdo())->setModel(new AgentRecord());
        $records->getQuery()->select('access_agents.*')->selectRaw(
            'to_json(array(select permission_id from access_agent_permissions where agent_id = access_agents.id order by permission_id)) as permission_ids'
        );

        return $records;
    }
}
