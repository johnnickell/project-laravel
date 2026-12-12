<?php

declare(strict_types=1);

namespace Tests\Postgres;

use Closure;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentCredentialId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryFailure;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPermissionDefinition;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyChangeAction;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Query\PreviewManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\DisposablePostgres;
use Tests\TestCase;

final class FirstAdminInvitationTest extends TestCase
{
    public function test_second_operator_cannot_admit_bootstrap_while_the_postgres_lock_is_held(): void
    {
        $holder = DisposablePostgres::connect($this->app, 'holder');
        $contender = DisposablePostgres::connect($this->app, 'contender');
        $this->app->instance(Connection::class, $contender);
        $holder->selectOne('select pg_advisory_lock(61835, 178)');
        try {
            self::assertSame(1, Artisan::call('access:bootstrap-first-admin', ['email' => 'contender@example.test', '--confirm-bootstrap' => true]));
            self::assertStringContainsString('Another first-admin bootstrap is in progress.', Artisan::output());
        } finally {
            $holder->selectOne('select pg_advisory_unlock(61835, 178)');
        }
    }

    public function test_empty_agent_authority_has_no_permission_assignment(): void
    {
        $this->withInvitationSchema(function (): void {
            $agents = $this->app->make(AgentRepository::class);
            self::assertFalse($agents->hasPermissionAssignment(PermissionId::generate()));
        });
    }

    public function test_managed_policy_preview_sees_persisted_agent_membership(): void
    {
        $this->withInvitationSchema(function (Connection $connection): void {
            $at = new DateTimeImmutable('2026-10-24T12:00:00+00:00');
            $permission = PermissionId::generate();
            $name = PermissionName::fromString('READ_FIXTURE');
            $this->app->make(PermissionRepository::class)->add(Permission::defineManaged($permission, $name, PermissionTier::ADMIN_SAFE, $at));
            $preview = new PreviewManagedPolicy(new ManagedPolicy([
                new ManagedPermissionDefinition($permission, $name, PermissionTier::SUPER_ADMIN_ONLY)
            ], []));
            $queries = $this->app->make(QueryBus::class);
            self::assertSame(ManagedPolicyChangeAction::RECONCILE, $queries->fetch($preview)->getPermissions()[0]->getAction());

            $agent = AgentId::generate();
            $credential = AgentCredentialId::generate();
            $connection->table('access_agents')->insert([
                'id'                             => $agent->toString(),
                'name'                           => 'policy fixture',
                'state'                          => 'active',
                'credential_id'                  => $credential->toString(),
                'credential_revision'            => 0,
                'credential_envelope'            => 'synthetic-encrypted-fixture',
                'permission_assignment_revision' => 1,
                'created_at'                     => $at->format(DATE_ATOM),
                'updated_at'                     => $at->format(DATE_ATOM)
            ]);
            $connection->table('access_agent_permissions')->insert([
                'agent_id'      => $agent->toString(),
                'permission_id' => $permission->toString()
            ]);
            $agents = $this->app->make(AgentRepository::class);
            self::assertTrue($agents->hasPermissionAssignment($permission));
            self::assertEquals([$permission], $agents->getById($agent)?->getPermissionIds());
            self::assertEquals($agent, $agents->getByCredentialId($credential)?->getId());

            $this->expectException(RuleViolation::class);
            $this->expectExceptionMessage('Protected promotion conflicts with Agent membership.');
            $queries->fetch($preview);
        });
    }

    public function test_rollback_suppresses_issuance_and_explicit_resume_keeps_the_reserved_identity(): void
    {
        $this->withInvitationSchema(function (Connection $db): void {
            $arguments = ['email' => 'first@example.test', '--confirm-bootstrap' => true];
            $audit = $this->app->make(AuditEvidenceRepository::class);
            $fault = self::createStub(AuditEvidenceRepository::class);
            $fault->method('add')->willReturnCallback(static function ($evidence) use ($audit): void {
                if (($evidence->toArray()['action'] ?? null) === 'user.invited') {
                    throw new RuntimeException('Forced rollback before issuing commit.');
                }
                $audit->add($evidence);
            });
            $this->app->instance(AuditEvidenceRepository::class, $fault);

            self::assertSame(1, Artisan::call('access:bootstrap-first-admin', $arguments));
            self::assertSame(0, $db->table('access_activation_grants')->count());
            self::assertSame(0, $db->table('access_users')->count());
            Queue::assertNothingPushed();
            $reservation = $db->table('access_first_admin')->first(['user_id']);
            self::assertNotNull($reservation);
            self::assertSame(1, Artisan::call('access:bootstrap-first-admin', ['email' => 'other@example.test', '--confirm-bootstrap' => true]));

            $this->app->instance(AuditEvidenceRepository::class, $audit);
            self::assertSame(0, Artisan::call('access:bootstrap-first-admin', $arguments + ['--resume' => $reservation->user_id]));
            self::assertSame($reservation->user_id, $db->table('access_activation_grants')->sole()->user_id);
            self::assertSame($reservation->user_id, $db->table('access_user_roles')->sole()->user_id);
            Queue::assertCount(1);
        });
    }

    public function test_committed_claim_is_discovered_at_lease_and_grant_boundaries(): void
    {
        $this->withInvitationSchema(function (Connection $db): void {
            [$grants, $initial] = $this->bootstrapGrant($db);
            $at = $initial->getDelivery()->getNextAttemptAt();
            $lease = $at->modify('+5 minutes');
            $expires = $initial->getExpiresAt();
            $claimed = $initial->claimDelivery(CredentialDeliveryClaimToken::generate(), $at, $lease);
            self::assertTrue($db->transaction(static fn () => $grants->replace($initial, $claimed)));

            self::assertSame([], $grants->findDue($lease->modify('-1 microsecond'), 1));
            self::assertSame([], $grants->findExpired($expires->modify('-1 microsecond'), 1));
            $id = $initial->getDelivery()->getId();
            $due = $grants->findDue($lease, 1);
            self::assertCount(1, $due);
            self::assertTrue($id->equals($due[0]->getDeliveryId()));

            // Reproduce and repair the persisted projection from an earlier development checkout.
            $db->table('access_activation_grants')->where('delivery_id', $id->toString())->update(['recoverable' => false]);
            self::assertSame([], $grants->findDue($lease, 1));
            $backfill = require database_path('migrations/2026_09_01_000003_repair_claimed_invitation_discovery.php');
            $backfill->up($db);
            self::assertCount(1, $grants->findDue($lease, 1));
            self::assertSame([], $grants->findDue($expires, 1));
            $expired = $grants->findExpired($expires, 1);
            self::assertCount(1, $expired);
            self::assertTrue($id->equals($expired[0]->getDeliveryId()));

            $this->setDeliveryClock($expires);
            $this->app->make(CommandBus::class)->execute(new ExpireInvitationDelivery(SystemId::generate(), $initial->getUserId(), $id, $expires));
            $stored = $grants->getByDeliveryId($id);
            self::assertSame(2, $stored->getRevision());
            self::assertSame(CredentialDeliveryStatus::EXPIRED, $stored->getDelivery()->getStatus());
            self::assertFalse($stored->getDelivery()->hasRecoverableMaterial());
            self::assertSame([], $grants->findExpired($expires, 1));
            self::assertSame(1, $db->table('access_restricted_audit')->where('evidence->action', 'user.invitation_delivery.expired')->count());
        });
    }

    public function test_retryable_provider_failure_near_expiry_records_the_terminal_outcome(): void
    {
        $this->withInvitationSchema(function (Connection $db): void {
            [$grants, $initial] = $this->bootstrapGrant($db);
            $at = $initial->getExpiresAt()->modify('-1 second');
            $this->setDeliveryClock($at);
            $provider = self::createMock(CredentialDeliveryProvider::class);
            $provider->expects(self::once())->method('deliver')->willReturn(CredentialDeliveryOutcome::RETRYABLE_FAILURE);
            $this->app->instance(CredentialDeliveryProvider::class, $provider);
            $id = $initial->getDelivery()->getId();
            $this->app->make(CommandBus::class)->execute(new DeliverUserInvitation(SystemId::generate(), $initial->getUserId(), $id));

            $stored = $grants->getByDeliveryId($id);
            self::assertSame(2, $stored->getRevision());
            self::assertSame(CredentialDeliveryStatus::EXPIRED, $stored->getDelivery()->getStatus());
            self::assertSame(CredentialDeliveryFailure::RETRYABLE_PROVIDER, $stored->getDelivery()->getLastFailure());
            self::assertEquals($at, $stored->getDelivery()->getLastOutcomeAt());
            self::assertFalse($stored->getDelivery()->hasRecoverableMaterial());
            self::assertSame([], $grants->findExpired($initial->getExpiresAt(), 1));
            $audit = $db->table('access_restricted_audit')->where('evidence->action', 'user.invitation_delivery.failed')->sole(['evidence']);
            $evidence = json_decode($audit->evidence, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('expired', $evidence['facts']['delivery_status']);
            self::assertSame(CredentialDeliveryFailure::RETRYABLE_PROVIDER->value, $evidence['facts']['failure']);
        });
    }

    /** @return array{ActivationGrantRepository, ActivationGrant} */
    private function bootstrapGrant(Connection $db): array
    {
        self::assertSame(0, Artisan::call('access:bootstrap-first-admin', ['email' => 'first@example.test', '--confirm-bootstrap' => true]));
        $grants = $this->app->make(ActivationGrantRepository::class);
        $initial = $grants->getLatestByUserId(UserId::fromString($db->table('access_first_admin')->sole()->user_id));
        self::assertNotNull($initial);

        return [$grants, $initial];
    }

    private function setDeliveryClock(DateTimeImmutable $at): void
    {
        $clock = self::createStub(Clock::class);
        $clock->method('now')->willReturn($at);
        $this->app->instance(Clock::class, $clock);
    }

    private function withInvitationSchema(Closure $test): void
    {
        $db = DisposablePostgres::connect($this->app);
        $this->app->instance(Connection::class, $db);
        $this->app->instance('db.connection', $db);
        $migrations = [
            require database_path('migrations/2026_09_01_000001_create_access_control_authority.php'),
            require database_path('migrations/2026_09_01_000002_create_first_admin_invitation.php'),
            require database_path('migrations/2026_09_01_000004_create_agent_authority.php')
        ];
        foreach ($migrations as $migration) {
            $migration->up($db);
        }
        // Avoid empty APP_KEY in arbitrary developer configuration without exposing any credential.
        $this->app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('K', 32)));
        Queue::fake();
        try {
            $test($db);
        } finally {
            foreach (array_reverse($migrations) as $migration) {
                $migration->down($db);
            }
        }
    }
}
