<?php

declare(strict_types=1);

namespace Tests\Postgres;

use App\Adapter\Persistence\Postgres\StoredActivationGrant;
use Closure;
use DateInterval;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentCredentialId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentRepository;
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
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Mail\Message;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage as TransportMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\Process;
use Tests\Support\DisposablePostgres;
use Tests\TestCase;

final class FirstAdminInvitationTest extends TestCase
{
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

    public function test_ambiguous_restore_refuses_confirmed_bootstrap_without_writes(): void
    {
        $db = DisposablePostgres::connect($this->app);
        // Fence before loading the schema. This already-open connection did not inherit the database default.
        $db->statement('ALTER DATABASE fight_test SET fight.bootstrap_restore = blocked');
        try {
            $this->withInvitationSchema(function (Connection $db): void {
                $installation = $db->table('access_bootstrap_installation')->sole();
                self::assertNull($installation->user_id);

                self::assertSame(1, Artisan::call('access:bootstrap:admin', [
                    'email'     => 'first@example.test',
                    '--confirm' => true
                ]));
                self::assertStringContainsString('Bootstrap refused', Artisan::output());
                self::assertEquals($installation, $db->table('access_bootstrap_installation')->sole());
                foreach (['access_users', 'access_user_roles', 'access_roles', 'access_permissions', 'access_activation_grants'] as $table) {
                    self::assertSame(0, $db->table($table)->count());
                }
                Queue::assertNothingPushed();
            }, connection: $db);
        } finally {
            $db->statement('ALTER DATABASE fight_test RESET fight.bootstrap_restore');
        }
    }

    public function test_an_ordinary_user_closes_bootstrap_without_writes(): void
    {
        $this->withInvitationSchema(function (Connection $db): void {
            $user = User::invite(UserId::generate(), EmailAddress::fromString('ordinary@example.test'), new DateTimeImmutable());
            $db->transaction(fn () => $this->app->make(UserRepository::class)->add($user));
            $stored = $db->table('access_users')->sole();
            $installation = $db->table('access_bootstrap_installation')->sole();

            self::assertSame(1, Artisan::call('access:bootstrap:admin first@example.test --confirm'));
            self::assertStringContainsString('Setup is closed if any User exists', Artisan::output());
            self::assertEquals($stored, $db->table('access_users')->sole());
            self::assertEquals($installation, $db->table('access_bootstrap_installation')->sole());
            foreach (['access_user_roles', 'access_roles', 'access_permissions', 'access_role_permissions', 'access_activation_grants', 'access_restricted_audit'] as $table) {
                self::assertSame(0, $db->table($table)->count(), $table);
            }
            Queue::assertNothingPushed();
        });
    }

    public function test_confirmation_precedes_setup_and_permanent_evidence_outlives_the_account(): void
    {
        $this->withInvitationSchema(function (Connection $db): void {
            $arguments = ['email' => 'first@example.test'];
            self::assertSame(2, Artisan::call('access:bootstrap:admin', $arguments));
            self::assertSame(0, $db->table('access_users')->count());
            self::assertSame(0, $db->table('access_activation_grants')->count());
            Queue::assertNothingPushed();

            [$grants, $grant] = $this->bootstrapGrant($db);
            $userId = $grant->getUserId()->toString();
            $output = Artisan::output();
            self::assertStringContainsString('Bootstrap User ID: '.$userId, $output);
            self::assertStringContainsString('Pending Super Admin prepared.', $output);
            self::assertSame(UserState::PENDING_ACTIVATION->value, $db->table('access_users')->sole()->state);
            $evidence = $db->table('access_bootstrap_installation')->sole();
            self::assertSame($userId, $evidence->user_id);
            self::assertSame($grant->getDelivery()->getId()->toString(), $evidence->activation_delivery_id);
            self::assertSame(SystemId::generate()->toString(), $evidence->system_id);
            self::assertTrue($grant->isBootstrap());
            self::assertSame(['ROLE_SUPER_ADMIN', 'ROLE_USER'], $db->table('access_user_roles')
                ->join('access_roles', 'access_user_roles.role_id', '=', 'access_roles.id')->orderBy('name')->pluck('name')->all());
            Queue::assertCount(1);

            $db->table('access_activation_grants')->delete();
            $db->table('access_user_roles')->delete();
            $db->table('access_users')->delete();
            self::assertSame(1, Artisan::call('access:bootstrap:admin', $arguments + ['--confirm' => true]));
            self::assertStringContainsString('Bootstrap refused', Artisan::output());
            self::assertSame($userId, $db->table('access_bootstrap_installation')->sole()->user_id);
            self::assertNull($grants->getLatestByUserId($grant->getUserId()));
            Queue::assertCount(1);
        });
    }

    public function test_bootstrap_recovery_uses_the_current_generation_and_retires_the_old_one(): void
    {
        $this->withInvitationSchema(function (Connection $db): void {
            [$grants, $initial] = $this->bootstrapGrant($db);
            $id = $initial->getUserId();
            $delivery = $initial->getDelivery()->getId();
            $actor = SystemId::generate();
            $this->setDeliveryClock($initial->getDelivery()->getNextAttemptAt());
            $provider = self::createStub(CredentialDeliveryProvider::class);
            $provider->method('deliver')->willReturn(CredentialDeliveryOutcome::PERMANENT_FAILURE);
            $this->app->instance(CredentialDeliveryProvider::class, $provider);
            $this->app->make(CommandBus::class)->execute(new DeliverUserInvitation($actor, $id, $delivery));

            $inspect = 'access:bootstrap:invitation '.$id->toString();
            $resend = $inspect.' resend '.$delivery->toString().' --confirm';
            self::assertSame(0, Artisan::call($inspect));
            $output = Artisan::output();
            self::assertStringContainsString($delivery->toString(), $output);
            self::assertStringContainsString('permanent_failure', $output);
            self::assertSame(0, Artisan::call($resend));

            $successor = $grants->getLatestByUserId($id);
            self::assertNotNull($successor);
            self::assertTrue($successor->isBootstrap());
            self::assertNotEquals($delivery, $successor->getDelivery()->getId());
            self::assertNotNull($grants->getByDeliveryId($delivery)?->getRevokedAt());
            self::assertSame($delivery->toString(), $db->table('access_bootstrap_installation')->sole()->activation_delivery_id);
            self::assertSame(0, Artisan::call($inspect));
            self::assertStringContainsString('Delivery ID: '.$successor->getDelivery()->getId()->toString(), Artisan::output());
            self::assertSame(1, Artisan::call($resend));
            self::assertStringContainsString('Recovery refused', Artisan::output());
            self::assertSame(2, $db->table('access_activation_grants')->count());
        });
    }

    public function test_resend_cannot_cross_the_postgres_live_expiry_fence(): void
    {
        $this->withInvitationSchema(function (Connection $db): void {
            $expiresAt = new DateTimeImmutable(
                $db->selectOne("select clock_timestamp() + interval '5 seconds' as expires_at")->expires_at
            );
            $this->setDeliveryClock($expiresAt->sub(new DateInterval('P7D')));
            [$grants, $initial] = $this->bootstrapGrant($db);
            $id = $initial->getUserId();
            $delivery = $initial->getDelivery()->getId();
            $provider = self::createStub(CredentialDeliveryProvider::class);
            $provider->method('deliver')->willReturn(CredentialDeliveryOutcome::PERMANENT_FAILURE);
            $this->app->instance(CredentialDeliveryProvider::class, $provider);
            $this->app->make(CommandBus::class)->execute(new DeliverUserInvitation(SystemId::generate(), $id, $delivery));
            $failed = $grants->getLatestByUserId($id);
            self::assertNotNull($failed);
            self::assertTrue($failed->canResendAt($initial->getDelivery()->getNextAttemptAt()));

            $holder = $this->grantWriteLockHolder($db, $expiresAt);
            $db->statement("SET lock_timeout = '10s'");
            try {
                $holder->start();
                self::assertTrue($holder->waitUntil(
                    static fn (string $type, string $output): bool => $type === Process::OUT && $output === "locked\n"
                ));
                $result = Artisan::call('access:bootstrap:invitation', [
                    'user'      => $id->toString(),
                    'operation' => 'resend',
                    'delivery'  => $delivery->toString(),
                    '--confirm' => true
                ]);
                self::assertSame(0, $holder->wait(), $holder->getErrorOutput());
                self::assertSame(1, $result);
                self::assertStringContainsString('Recovery refused', Artisan::output());
            } finally {
                $holder->stop(0);
                $db->statement('RESET lock_timeout');
            }
            self::assertEquals($failed, $grants->getLatestByUserId($id));
            self::assertSame(1, $db->table('access_activation_grants')->count());
        });
    }

    public function test_unfinished_legacy_reservation_keeps_an_empty_installation_closed(): void
    {
        $reserved = UserId::generate()->toString();
        $this->withInvitationSchema(function (Connection $db) use ($reserved): void {
            self::assertSame(1, Artisan::call('access:bootstrap:admin', [
                'email'     => 'first@example.test',
                '--confirm' => true
            ]));
            self::assertSame($reserved, $db->table('access_first_admin')->sole()->user_id);
            self::assertSame(0, $db->table('access_bootstrap_installation')->count());
            self::assertSame(0, $db->table('access_users')->count());
            self::assertSame(0, $db->table('access_activation_grants')->count());
            Queue::assertNothingPushed();
        }, static function (Connection $db) use ($reserved): void {
            $db->table('access_first_admin')->insert([
                'singleton' => true,
                'user_id'   => $reserved,
                'email'     => 'legacy@example.test'
            ]);
        });
    }

    public function test_preexisting_invitation_remains_ordinary_and_ineligible_for_bootstrap_recovery(): void
    {
        $at = new DateTimeImmutable();
        $id = UserId::generate();
        $email = EmailAddress::fromString('ordinary@example.test');
        $legacy = ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $id,
            ActivationCredential::fromString('only-test-material'),
            $at,
            $at->modify('+7 days'),
            $email,
            'synthetic-ciphertext'
        );
        $this->withInvitationSchema(function (Connection $db) use ($id, $legacy): void {
            $grants = $this->app->make(ActivationGrantRepository::class);
            $current = $grants->getLatestByUserId($id);
            self::assertNotNull($current);
            self::assertFalse($current->isBootstrap());
            self::assertSame($legacy->getDelivery()->getId()->toString(), $current->getDelivery()->getId()->toString());
            self::assertSame(1, Artisan::call('access:bootstrap:invitation', ['user' => $id->toString()]));
            self::assertSame(1, Artisan::call('access:bootstrap:admin', ['email' => 'first@example.test', '--confirm' => true]));
            self::assertSame(1, $db->table('access_users')->count());
            self::assertSame(1, $db->table('access_activation_grants')->count());
            Queue::assertNothingPushed();
        }, function (Connection $db) use ($at, $id, $email, $legacy): void {
            $db->transaction(function () use ($db, $at, $id, $email, $legacy): void {
                $this->app->make(UserRepository::class)->add(User::invite($id, $email, $at));
                $row = StoredActivationGrant::fields($legacy);
                unset($row['bootstrap']);
                $db->table('access_activation_grants')->insert($row);
            });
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

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_ordinary_invitation_uses_live_admission_and_commits_before_delivery(bool $mailAccepted): void
    {
        $this->withInvitationSchema(function (Connection $db) use ($mailAccepted): void {
            [$grants, $bootstrap] = $this->bootstrapGrant($db);
            $actor = $bootstrap->getUserId();
            $now = $bootstrap->getDelivery()->getNextAttemptAt();
            $this->setDeliveryClock($now);
            $headers = $this->activateInviter($actor, $db, $now);

            $endpoint = '/api/v1/invitations';
            $payload = ['email' => 'ordinary@example.test'];
            $this->postJson($endpoint, ['email' => 'not an address'], $headers)->assertBadRequest()
                ->assertExactJson(['status' => 'fail', 'data' => ['message' => 'Invalid input.']]);
            $this->postJson($endpoint, $payload + ['role' => 'ROLE_SUPER_ADMIN'], $headers)->assertBadRequest();
            $this->postJson($endpoint.'?email=ignored@example.test', $payload, $headers)->assertBadRequest();
            $this->postJson($endpoint, ['email' => 'FIRST@example.test'], $headers)->assertConflict()
                ->assertExactJson(['status' => 'fail', 'data' => ['message' => 'State conflict.']]);
            self::assertSame(1, $db->table('access_users')->count());
            self::assertSame(2, $db->table('access_user_roles')->count());
            self::assertSame(1, $db->table('access_activation_grants')->count());
            self::assertSame(0, $db->table('access_restricted_audit')->where('evidence->action', 'user.invited')->count());
            Queue::assertCount(1);

            $response = $this->postJson($endpoint, $payload, $headers)->assertCreated()
                ->assertHeader('Cache-Control', 'no-store, private');
            $id = UserId::fromString($response->json('data.user_id'));
            $response->assertExactJson(['status' => 'success', 'data' => ['user_id' => $id->toString()]]);
            Queue::assertCount(2);

            $observed = DisposablePostgres::connect($this->app, 'invitation_observer');
            $user = $observed->table('access_users')->where('id', $id->toString())->sole();
            self::assertSame(UserState::PENDING_ACTIVATION->value, $user->state);
            self::assertSame($payload['email'], $user->email);
            self::assertSame(['ROLE_USER'], $observed->table('access_user_roles')->where('user_id', $id->toString())
                ->join('access_roles', 'access_user_roles.role_id', '=', 'access_roles.id')->pluck('name')->all());
            $audit = $observed->table('access_restricted_audit')->where('evidence->action', 'user.invited')->sole(['evidence']);
            self::assertSame($actor->toString(), json_decode($audit->evidence, true, flags: JSON_THROW_ON_ERROR)['actor']['id']);
            $grant = $grants->getLatestByUserId($id);
            self::assertNotNull($grant);
            self::assertFalse($grant->isBootstrap());
            self::assertSame(CredentialDeliveryStatus::PENDING, $grant->getDelivery()->getStatus());
            self::assertTrue($grant->getDelivery()->hasRecoverableMaterial());

            $this->app['config']->set('app.url', 'https://app.example.test');
            $this->app['config']->set('mail.default', 'private');
            $this->app['config']->set('mail.mailers.private', ['transport' => 'smtp', 'timeout' => 10]);
            $mailer = self::createMock(Mailer::class);
            $mailer->expects(self::once())->method('raw')->willReturnCallback(static function (string $text, callable $build) use ($id, $observed, $mailAccepted): ?SentMessage {
                self::assertTrue($observed->table('access_users')->where('id', $id->toString())->exists());
                self::assertTrue(str_contains($text, 'https://app.example.test/activate#user_id='.$id->toString().'&credential='));
                $from = new Address('from@example.test');
                $email = new Email()->from($from)->text($text);
                $build(new Message($email));
                self::assertSame('ordinary@example.test', $email->getTo()[0]->getAddress());
                self::assertSame('Activate your Fight account', $email->getSubject());

                return $mailAccepted ? new SentMessage(new TransportMessage($email, new Envelope($from, $email->getTo()))) : null;
            });
            $factory = self::createStub(Factory::class);
            $factory->method('mailer')->willReturn($mailer);
            $this->app->instance(Factory::class, $factory);
            $this->app->make(CommandBus::class)->execute(new DeliverUserInvitation($actor, $id, $grant->getDelivery()->getId()));
            $delivery = $grants->getLatestByUserId($id)?->getDelivery();
            self::assertNotNull($delivery);
            self::assertSame($mailAccepted ? CredentialDeliveryStatus::DELIVERED : CredentialDeliveryStatus::RETRY_PENDING, $delivery->getStatus());
            self::assertSame(! $mailAccepted, $delivery->hasRecoverableMaterial());
            self::assertTrue($delivery->getId()->equals($grant->getDelivery()->getId()));

            $permission = $db->table('access_permissions')->where('name', 'INVITE_USERS')->sole();
            self::assertSame('01a28480-1c01-4342-a261-6b16a5a019d8', $permission->id);
            self::assertSame(PermissionTier::ADMIN_SAFE->value, $permission->tier);
            $db->table('access_role_permissions')->where('permission_id', $permission->id)->delete();
            $this->postJson($endpoint, ['email' => 'invalid'], $headers)->assertForbidden()
                ->assertExactJson(['status' => 'fail', 'data' => ['message' => 'Permission denied.']]);
            self::assertSame(2, $db->table('access_users')->count());
            self::assertSame(3, $db->table('access_user_roles')->count());
            self::assertSame(2, $db->table('access_activation_grants')->count());
            self::assertSame(1, $db->table('access_restricted_audit')->where('evidence->action', 'user.invited')->count());
            Queue::assertCount(2);
        });
    }

    /** @return array<string, string> */
    private function activateInviter(UserId $actor, Connection $db, DateTimeImmutable $now): array
    {
        $users = $this->app->make(UserRepository::class);
        $pending = $users->getById($actor);
        self::assertNotNull($pending);
        $active = clone $pending;
        $active->activate(PasswordHash::fromString(password_hash('synthetic fixture password', PASSWORD_BCRYPT, ['cost' => 4])), $now);
        $session = RefreshSession::start(
            RefreshSessionId::generate(),
            $actor,
            RefreshCredential::fromString(str_repeat('ab', 32)),
            $now,
            $now->modify('+1 hour'),
            $now->modify('+2 hours'),
            $active->getAuthenticationVersion(),
            false
        );
        self::assertTrue($db->transaction(static fn (): bool => $users->replaceAuthenticationAuthorityAndAddRefreshSession($pending, $active, $session)));
        $key = bin2hex(random_bytes(32));
        $issuer = 'https://issuer.example.test';
        $audience = 'invitation-api';
        $this->app['config']->set('fight.security.access', ['active' => $key, 'issuer' => $issuer, 'audience' => $audience]);
        $token = new JwtEncoder($key)->encode([
            'sub'          => $actor->toString(),
            'sid'          => $session->getId()->toString(),
            'type'         => 'access',
            'auth_version' => $active->getAuthenticationVersion(),
            'iat'          => $now->getTimestamp(),
            'iss'          => $issuer,
            'aud'          => $audience
        ], new DateTimeImmutable('@'.($now->getTimestamp() + 900)));

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_delivery_mail_uses_the_persisted_invited_user_not_the_delivery_id(): void
    {
        $this->withInvitationSchema(function (Connection $db): void {
            [$grants, $initial] = $this->bootstrapGrant($db);
            $id = $initial->getDelivery()->getId();
            $invitedUser = $db->table('access_bootstrap_installation')->sole(['user_id'])->user_id;
            $this->setDeliveryClock($initial->getDelivery()->getNextAttemptAt());
            $this->app['config']->set('app.url', 'https://app.example.test');
            $this->app['config']->set('mail.default', 'private');
            $this->app['config']->set('mail.mailers.private', ['transport' => 'smtp', 'timeout' => 10]);
            $hasExpectedLink = false;
            $mailer = self::createStub(Mailer::class);
            $mailer->method('raw')->willReturnCallback(static function (string $text, callable $build) use ($invitedUser, $id, &$hasExpectedLink): SentMessage {
                $hasExpectedLink = str_contains($text, 'https://app.example.test/activate#user_id='.$invitedUser.'&credential=')
                    && ! str_contains($text, $id->toString());
                $from = new Address('from@example.test');
                $email = new Email()->from($from)->text($text);
                $build(new Message($email));

                return new SentMessage(new TransportMessage($email, new Envelope($from, $email->getTo())));
            });
            $factory = self::createStub(Factory::class);
            $factory->method('mailer')->willReturn($mailer);
            $this->app->instance(Factory::class, $factory);

            $this->app->make(CommandBus::class)->execute(new DeliverUserInvitation(SystemId::generate(), $initial->getUserId(), $id));

            self::assertTrue($hasExpectedLink);
            self::assertSame(CredentialDeliveryStatus::DELIVERED, $grants->getByDeliveryId($id)?->getDelivery()->getStatus());
        });
    }

    public function test_redemption_persists_consumed_authority_and_clears_recoverable_invitation_material(): void
    {
        $this->withInvitationSchema(function (Connection $db): void {
            [$grants, $issued] = $this->bootstrapGrant($db);
            $at = $issued->getDelivery()->getNextAttemptAt();
            $consumed = $issued->consume($at);

            self::assertTrue($db->transaction(static fn () => $grants->replace($issued, $consumed)));
            $stored = $grants->getById($issued->getId());
            self::assertEquals($at, $stored->getConsumedAt());
            self::assertSame($issued->getRevision() + 1, $stored->getRevision());
            self::assertFalse($stored->getDelivery()->hasRecoverableMaterial());
            self::assertSame([], $grants->findDue($at, 1));
            self::assertFalse($db->transaction(static fn () => $grants->replace($issued, $consumed)));
        });
    }

    public function test_authentication_authority_and_first_session_commit_together(): void
    {
        $this->withInvitationSchema(function (Connection $db): void {
            [, $issued] = $this->bootstrapGrant($db);
            $users = $this->app->make(UserRepository::class);
            $sessions = $this->app->make(RefreshSessionRepository::class);
            $expected = $users->getById($issued->getUserId());
            self::assertNotNull($expected);
            $at = $expected->getUpdatedAt()->modify('+1 second');
            $replacement = clone $expected;
            $replacement->activate(PasswordHash::fromString(password_hash('synthetic fixture password', PASSWORD_BCRYPT, ['cost' => 4])), $at);
            $credential = RefreshCredential::fromString(str_repeat('a', 64));
            $session = RefreshSession::start(RefreshSessionId::generate(), $replacement->getId(), $credential, $at, $at->modify('+1 hour'), $at->modify('+2 hours'), $replacement->getAuthenticationVersion(), false);
            $wrongSession = RefreshSession::start(RefreshSessionId::generate(), UserId::generate(), $credential, $at, $at->modify('+1 hour'), $at->modify('+2 hours'), $replacement->getAuthenticationVersion(), false);

            self::assertFalse($db->transaction(static fn () => $users->replaceAuthenticationAuthorityAndAddRefreshSession($expected, $replacement, $wrongSession)));
            self::assertSame(UserState::PENDING_ACTIVATION, $users->getById($expected->getId())?->getState());
            self::assertNull($sessions->getById($wrongSession->getId()));
            self::assertTrue($db->transaction(static fn () => $users->replaceAuthenticationAuthorityAndAddRefreshSession($expected, $replacement, $session)));
            self::assertSame(UserState::ACTIVE, $users->getById($expected->getId())?->getState());
            self::assertEquals($session->getId(), $sessions->getByCredential($credential)?->getId());
            self::assertFalse($db->transaction(static fn () => $users->replaceAuthenticationAuthorityAndAddRefreshSession($expected, $replacement, $session)));

            $active = $users->getById($expected->getId());
            self::assertNotNull($active);
            $login = clone $active;
            $login->recordSuccessfulLogin($at);
            $colliding = RefreshSession::start(RefreshSessionId::generate(), $active->getId(), $credential, $at, $at->modify('+1 hour'), $at->modify('+2 hours'), $active->getAuthenticationVersion(), false);
            $db->transaction(static function () use ($users, $sessions, $active, $login, $colliding): void {
                try {
                    $users->replaceAuthenticationAuthorityAndAddRefreshSession($active, $login, $colliding);
                    self::fail('A duplicate session digest was accepted.');
                } catch (QueryException $error) {
                    self::assertSame('23505', $error->getCode());
                }
                self::assertSame($active->getAuthenticationAuthorityRevision(), $users->getById($active->getId())?->getAuthenticationAuthorityRevision());
                self::assertNull($sessions->getById($colliding->getId()));
            });

            $freshCredential = RefreshCredential::fromString(str_repeat('b', 64));
            $rotateAt = $at->modify('+5 minutes');
            $rotated = $session->rotate($freshCredential, $rotateAt, $rotateAt->modify('+1 hour'));
            self::assertTrue($db->transaction(static fn () => $sessions->replace($session, $rotated)));
            self::assertFalse($db->transaction(static fn () => $sessions->replace($session, $rotated)));
            self::assertNull($sessions->getByCredential($credential));
            $storedRotation = $sessions->getByCredential($freshCredential);
            self::assertSame(1, $storedRotation?->getRevision());
            self::assertEquals($session->getId(), $sessions->getByUsedCredential($credential)?->getId());
            self::assertTrue($storedRotation?->matchesMostRecentlyUsedCredentialWithin($credential, $rotateAt, new DateInterval('PT1S')));
        });
    }

    /** @return array{ActivationGrantRepository, ActivationGrant} */
    private function bootstrapGrant(Connection $db): array
    {
        self::assertSame(0, Artisan::call('access:bootstrap:admin', ['email' => 'first@example.test', '--confirm' => true]));
        $grants = $this->app->make(ActivationGrantRepository::class);
        $initial = $grants->getLatestByUserId(UserId::fromString($db->table('access_bootstrap_installation')->sole()->user_id));
        self::assertNotNull($initial);

        return [$grants, $initial];
    }

    private function grantWriteLockHolder(Connection $db, DateTimeImmutable $expiresAt): Process
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $db = Tests\Support\DisposablePostgres::connect($app);
            $db->beginTransaction();
            $db->statement('LOCK TABLE access_activation_grants IN SHARE MODE');
            echo "locked\n";

            do {
                $state = $db->selectOne(
                    'select clock_timestamp() < ?::timestamptz as live, pg_backend_pid() = any(pg_blocking_pids(?::int)) as blocking',
                    [$argv[2], $argv[1]]
                );
                if (! $state->live) {
                    fwrite(STDERR, "Resend did not block before expiry.\n");
                    exit(1);
                }
                if (! $state->blocking) {
                    usleep(10000);
                }
            } while (! $state->blocking);

            $db->selectOne('select pg_sleep_until(?::timestamptz)', [$argv[2]]);
            $db->commit();
            PHP;
        $backend = (string) $db->selectOne('select pg_backend_pid() as pid')->pid;

        return new Process([PHP_BINARY, '-r', $script, $backend, $expiresAt->format('Y-m-d H:i:s.uP')], base_path(), [
            'APP_ENV' => 'testing'
        ], timeout: 12);
    }

    private function setDeliveryClock(DateTimeImmutable $at): void
    {
        $clock = self::createStub(Clock::class);
        $clock->method('now')->willReturn($at);
        $this->app->instance(Clock::class, $clock);
    }

    private function withInvitationSchema(Closure $test, ?Closure $beforeBootstrapMigration = null, ?Connection $connection = null): void
    {
        $db = $connection ?? DisposablePostgres::connect($this->app);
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
        $beforeBootstrapMigration?->__invoke($db);
        $bootstrap = require database_path('migrations/2026_09_01_000005_create_atomic_bootstrap_evidence.php');
        $bootstrap->up($db);
        // Avoid empty APP_KEY in arbitrary developer configuration without exposing any credential.
        $this->app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('K', 32)));
        Queue::fake();
        try {
            $test($db);
        } finally {
            $db->getSchemaBuilder()->drop('access_bootstrap_installation');
            foreach (array_reverse($migrations) as $migration) {
                $migration->down($db);
            }
        }
    }
}
