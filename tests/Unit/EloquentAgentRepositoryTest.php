<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Persistence\Repository\EloquentAgentRepository;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentCredentialId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\Common\Domain\Repository\Pagination;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\TestCase;

final class EloquentAgentRepositoryTest extends TestCase
{
    public function test_reads_exact_agent_authority_and_lists_persisted_assignments(): void
    {
        $agent = AgentId::generate();
        $credential = AgentCredentialId::generate();
        $permission = PermissionId::generate();
        $record = (object) [
            'id'                             => $agent->toString(),
            'name'                           => 'policy fixture',
            'state'                          => 'active',
            'credential_id'                  => $credential->toString(),
            'credential_revision'            => 2,
            'credential_envelope'            => 'fixture-encrypted-envelope',
            'permission_assignment_revision' => 3,
            'permission_ids'                 => json_encode([$permission->toString()], JSON_THROW_ON_ERROR),
            'created_at'                     => '2026-10-24T12:00:00+00:00',
            'updated_at'                     => '2026-10-24T12:00:00+00:00'
        ];
        $connection = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])->onlyMethods(['select'])->getMock();
        $connection->method('select')->willReturnCallback(static function (string $sql, array $bindings, bool $useReadPdo) use ($agent, $credential, $permission, $record): array {
            self::assertFalse($useReadPdo);

            return match (true) {
                str_contains($sql, 'count(*)') => [(object) ['aggregate' => 1]],
                str_contains($sql, 'as "exists"') => [(object) ['exists' => $bindings === [$permission->toString()]]],
                str_contains($sql, 'order by "id" asc limit 1') => [$record],
                $bindings === [$agent->toString()], $bindings === [$credential->toString()] => [$record],
                default => []
            };
        });
        $previous = Model::getConnectionResolver();
        $resolver = new ConnectionResolver(['fixture' => $connection]);
        $resolver->setDefaultConnection('fixture');
        Model::setConnectionResolver($resolver);
        try {
            $agents = new EloquentAgentRepository($connection);
            $stored = $agents->getById($agent);
            self::assertEquals($agent, $stored?->getId());
            self::assertEquals([$permission], $stored->getPermissionIds());
            self::assertSame(2, $stored->getCredentialRevision());
            self::assertNull($agents->getById(AgentId::generate()));
            self::assertEquals($agent, $agents->getByCredentialId($credential)?->getId());
            self::assertNull($agents->getByCredentialId(AgentCredentialId::generate()));
            self::assertTrue($agents->hasPermissionAssignment($permission));
            self::assertFalse($agents->hasPermissionAssignment(PermissionId::generate()));
            $page = $agents->getAll(new Pagination(1, 1));
            self::assertSame(1, $page->totalRecords());
            self::assertEquals($agent, $page->records()->toArray()[0]->getId());
        } finally {
            if ($previous === null) {
                Model::unsetConnectionResolver();
            } else {
                Model::setConnectionResolver($previous);
            }
        }
    }
}
