<?php

declare(strict_types=1);

namespace Tests\Postgres;

use App\Adapter\Persistence\Repository\EloquentPermissionRepository;
use App\Adapter\Persistence\Repository\EloquentRefreshSessionRepository;
use App\Adapter\Persistence\Repository\EloquentRoleRepository;
use App\Adapter\Persistence\Repository\EloquentUserRepository;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\SessionOperationAuthorization;
use Database\Seeders\AdminSessionAuthoritySeeder;
use DateInterval;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContext;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Event\RefreshSessionRevoked;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Messaging\Event\AllEvents;
use Fight\Common\Domain\Messaging\Event\CommandFailedEvent;
use Fight\Common\Domain\Messaging\Event\EventMessage;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Utility\ClassName;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Router;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\DisposablePostgres;
use Tests\Support\TrustedAdminSessionCalls;
use Tests\TestCase;

final class AdminSessionPersistenceTest extends TestCase
{
    private const string REASON = 'Restricted administrative reason';

    private Connection $primary;

    private Connection $other;

    private string $schema;

    private DateTimeImmutable $now;

    private Role $role;

    private UserId $actor;

    private RefreshSessionId $actorSession;

    private UserId $target;

    /** @var list<RefreshSessionRevoked> */
    private array $events = [];
    private int $failures = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->primary = DisposablePostgres::connect($this->app);
        $this->other = DisposablePostgres::connect($this->app, 'disposable_postgres_other');
        $this->schema = 'session_proof_'.bin2hex(random_bytes(8));
        $this->primary->statement('create schema '.$this->schema);
        foreach ([$this->primary, $this->other] as $connection) {
            $connection->statement('set search_path to '.$this->schema);
        }
        $migration = require __DIR__.'/../../database/migrations/2026_09_01_000001_create_access_control_authority.php';
        $migration->up($this->primary);
        new AdminSessionAuthoritySeeder()->run($this->primary);
        $this->now = new DateTimeImmutable('2026-10-24T12:00:00.123456+00:00');
        $this->role = new EloquentRoleRepository($this->primary)->getByName(RoleName::fromString(Role::SUPER_ADMIN_NAME));
        $this->actor = $this->user('actor', admin: true);
        $this->actorSession = $this->seedSession($this->actor);
        $this->target = $this->user('target');
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            $this->primary->unprepared('drop schema '.$this->schema.' cascade');
            $this->other->disconnect();
            $this->primary->disconnect();
        }
        parent::tearDown();
    }

    public function test_real_admin_session_routes_return_the_safe_page_and_commit_only_the_exact_revocation(): void
    {
        $token = $this->bearer();
        $first = $this->seedSession($this->target);
        $second = $this->seedSession($this->target);
        $this->seedSession($this->target, revoked: true);
        $this->seedSession($this->target, expired: true);
        $wrong = $this->seedSession($this->user('wrong'));
        $ids = [$first->toString(), $second->toString()];
        sort($ids);
        $path = '/api/v1/users/'.$this->target->toString().'/sessions';

        $this->head($path.'?page=2&per_page=1', $token)->assertOk()->assertContent('');
        $page = $this->get($path.'?page=2&per_page=1', $token)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeaderMissing('Set-Cookie');
        $page->assertExactJson(['status' => 'success', 'data' => [
            'page'          => 2,
            'per_page'      => 1,
            'total_records' => 2,
            'total_pages'   => 2,
            'records'       => [[
                'session_id'          => $ids[1],
                'browser_family'      => 'Unknown',
                'device_class'        => 'unknown',
                'created_at'          => '2026-10-24T11:00:00+00:00',
                'last_activity_at'    => '2026-10-24T11:00:00+00:00',
                'idle_expires_at'     => '2026-10-25T12:00:00+00:00',
                'absolute_expires_at' => '2026-10-26T12:00:00+00:00',
                'remembered'          => true,
                'current'             => false
            ]]
        ]]);
        foreach (['page=2&page=3', 'page=1001', 'sort=id'] as $invalid) {
            $this->get($path.'?'.$invalid, $token)->assertBadRequest();
        }
        $this->get('/api/v1/users/'.$this->actor->toString().'/sessions', $token)->assertForbidden();
        $this->get('/api/v1/users/'.UserId::generate()->toString().'/sessions', $token)->assertForbidden();

        $payload = ['reason' => '  '.self::REASON.'  '];
        $conflict = ['status' => 'fail', 'data' => ['message' => 'State conflict.']];
        foreach ([$wrong, $this->actorSession, RefreshSessionId::generate()] as $unavailable) {
            $this->deleteJson($path.'/'.$unavailable->toString(), $payload, $token)->assertConflict()->assertExactJson($conflict);
        }
        $this->deleteJson($path.'/'.$first->toString(), ['reason' => "not allowed\0here"], $token)->assertBadRequest();
        $missingUser = '/api/v1/users/'.UserId::generate()->toString().'/sessions/'.$first->toString();
        $this->deleteJson($missingUser, $payload, $token)->assertConflict()->assertExactJson($conflict);
        $self = '/api/v1/users/'.$this->actor->toString().'/sessions/'.$this->actorSession->toString();
        $this->deleteJson($self, $payload, $token)->assertForbidden();
        self::assertSame(0, $this->other->table('access_restricted_audit')->count());
        self::assertSame(0, new EloquentRefreshSessionRepository($this->other)->getById($wrong)->getRevision());
        self::assertSame([], $this->events);

        $this->deleteJson($path.'/'.$first->toString(), $payload, $token)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeaderMissing('Set-Cookie')
            ->assertExactJson(['status' => 'success', 'data' => null]);
        $this->deleteJson($path.'/'.$first->toString(), $payload, $token)->assertConflict()->assertExactJson($conflict);
        $this->get($path, $token)->assertOk()->assertJsonPath('data.total_records', 1)
            ->assertJsonPath('data.records.0.session_id', $second->toString());
        $this->assertCommitted($first);

        $admittedRequest = null;
        $this->app->make(Router::class)->bind('userId', function (string $value) use (&$admittedRequest): string {
            $admittedRequest = $this->app->make('request');
            self::assertTrue($admittedRequest->attributes->has(SecurityContext::class));

            return $value;
        });

        $this->get($path.'?per_page=101', $token)->assertBadRequest();
        self::assertNotNull($admittedRequest);
        self::assertFalse($admittedRequest->attributes->has(SecurityContext::class));
    }

    public function test_permission_removed_during_binding_does_not_cancel_the_admitted_request(): void
    {
        $token = $this->bearer();
        $id = $this->seedSession($this->target);
        $later = $this->seedSession($this->target);
        $path = '/api/v1/users/'.$this->target->toString().'/sessions';
        $bindings = 0;
        $admittedRequest = null;
        $this->app->make(Router::class)->bind('userId', function (string $value) use (&$bindings, &$admittedRequest): string {
            $bindings++;
            $admittedRequest = $this->app->make('request');
            $this->removeGrant('DELETE_SESSIONS');

            return $value;
        });

        $this->deleteJson($path.'/'.$id->toString(), ['reason' => self::REASON], $token)->assertOk();
        self::assertNotNull($admittedRequest);
        self::assertFalse($admittedRequest->attributes->has(SecurityContext::class));
        $this->deleteJson($path.'/'.$later->toString(), [], $token)->assertForbidden();
        self::assertSame(1, $bindings);
        $this->assertCommitted($id);
        self::assertSame(0, new EloquentRefreshSessionRepository($this->other)->getById($later)->getRevision());
        $this->get($path, $token)->assertOk();
    }

    public function test_stale_bearer_and_missing_read_grant_deny_before_binding(): void
    {
        $token = $this->bearer();
        $this->removeGrant('READ_SESSIONS');
        $path = '/api/v1/users/'.$this->target->toString().'/sessions';
        $id = $this->seedSession($this->target);
        $later = $this->seedSession($this->target);
        $router = $this->app->make(Router::class);
        $router->bind('userId', static fn () => self::fail('Denied read reached route binding.'));
        $this->get($path.'?page=invalid', $token)->assertForbidden();
        $router->bind('userId', static fn (string $value): string => $value);
        $this->deleteJson($path.'/'.$id->toString(), ['reason' => self::REASON], $token)->assertOk();

        $router->bind('userId', static fn () => self::fail('Stale identity reached route binding.'));
        $this->other->table('access_refresh_sessions')->where('id', $this->actorSession->toString())->update(['revoked' => true]);
        $this->deleteJson($path.'/'.$later->toString(), ['reason' => self::REASON], $token)
            ->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        $this->assertCommitted($id);
        self::assertSame(0, new EloquentRefreshSessionRepository($this->other)->getById($later)->getRevision());
    }

    public function test_event_failure_is_sanitized_after_committed_revocation(): void
    {
        $token = $this->bearer(failPublication: true);
        $session = $this->seedSession($this->target);
        $path = '/api/v1/users/'.$this->target->toString().'/sessions';

        $this->deleteJson($path.'/'.$session->toString(), ['reason' => self::REASON], $token)
            ->assertInternalServerError()->assertHeaderMissing('Retry-After')
            ->assertExactJson(['status' => 'error', 'message' => 'Internal server error.']);
        $this->assertCommitted($session);
        $this->get($path, $token)->assertOk()->assertJsonPath('data.total_records', 0);
    }

    /** @return array<string, string> */
    private function bearer(bool $failPublication = false): array
    {
        $this->entry($this->primary, $failPublication);
        $key = bin2hex(random_bytes(32));
        $issuer = 'https://issuer.example.test';
        $this->app['config']->set('fight.security.access', ['active' => $key, 'issuer' => $issuer, 'audience' => 'admin-api']);
        $token = new JwtEncoder($key)->encode([
            'sub'          => $this->actor->toString(),
            'sid'          => $this->actorSession->toString(),
            'type'         => 'access',
            'auth_version' => 3,
            'iat'          => $this->now->getTimestamp(),
            'iss'          => $issuer,
            'aud'          => 'admin-api'
        ], new DateTimeImmutable('@'.($this->now->getTimestamp() + 900)));

        return ['Authorization' => 'Bearer '.$token];
    }

    private function removeGrant(string $permission): void
    {
        $this->other->transaction(function () use ($permission): void {
            $this->other->table('access_role_permissions')->where('permission_id', function ($query) use ($permission): void {
                $query->select('id')->from('access_permissions')->where('name', $permission);
            })->delete();
            $this->other->table('access_roles')->where('id', $this->role->getId()->toString())->increment('revision');
        });
    }

    public function test_complete_authority_and_ordered_digests_round_trip(): void
    {
        $current = self::credential();
        $old = self::credential();
        $previous = self::credential();
        $id = $this->seedSession($this->target, credential: $current, history: [$old, $previous]);
        $users = new EloquentUserRepository($this->other, new EloquentRoleRepository($this->other));
        $user = $users->getByEmail(EmailAddress::fromString('ACTOR@EXAMPLE.TEST'));
        self::assertSame($this->actor->toString(), $user->getId()->toString());
        self::assertSame('actor@example.test', $user->getEmail()->toString());
        self::assertSame(UserState::ACTIVE, $user->getState());
        self::assertEquals($this->now, $user->getCreatedAt());
        self::assertEquals($this->now->modify('+1 second'), $user->getUpdatedAt());
        self::assertSame('pending-actor@example.test', $user->getPendingEmailChange()->toString());
        self::assertSame([3, 4, 5, 6, 7], [$user->getAuthenticationVersion(), $user->getAuthenticationAuthorityRevision(), $user->getAuthorizationAssignmentRevision(), $user->getEmailChangeReservationRevision(), $user->getCanonicalEmailRevision()]);
        self::assertSame([$this->role->getId()->toString()], array_map(static fn ($role): string => $role->toString(), $user->getRoleIds()));
        self::assertSame($this->primary->table('access_users')->where('id', $this->actor->toString())->value('password_hash'), $user->getPasswordHash()->toString());
        self::assertNull($users->getById(UserId::generate()));
        self::assertTrue(new EloquentRoleRepository($this->other)->getById($this->role->getId())->hasSameState($this->role));
        $permissions = new EloquentPermissionRepository($this->other);
        $permission = $permissions->getByName(PermissionName::fromString('READ_SESSIONS'));
        self::assertEquals($permission, $permissions->getById($permission->getId()));
        self::assertSame(PermissionTier::SUPER_ADMIN_ONLY, $permission->getTier());
        self::assertTrue($permission->isManaged());
        self::assertNull($permissions->getByName(PermissionName::fromString('MISSING')));
        $sessions = new EloquentRefreshSessionRepository($this->other);
        $session = $sessions->getById($id);
        self::assertSame($this->target->toString(), $session->getUserId()->toString());
        self::assertSame($id->toString(), $sessions->getByCredential($current)->getId()->toString());
        self::assertSame($id->toString(), $sessions->getByUsedCredential($old)->getId()->toString());
        self::assertNull($sessions->getByUsedCredential($current));
        self::assertNull($sessions->getByCredential($old));
        self::assertTrue($session->matchesMostRecentlyUsedCredentialWithin($previous, $this->now, new DateInterval('PT1S')));
        self::assertFalse($session->matchesMostRecentlyUsedCredentialWithin($old, $this->now, new DateInterval('PT1S')));
        self::assertEquals($this->now, $session->getLastActivityAt());
        self::assertEquals($this->now->modify('-1 hour'), $session->getCreatedAt());
        self::assertEquals($this->now->modify('+2 days'), $session->getAbsoluteExpiresAt());
        self::assertSame(2, $session->getRevision());
    }

    public function test_membership_indexes_support_reverse_lookups(): void
    {
        $schema = $this->other->getSchemaBuilder();
        self::assertContains(['role_id'], array_column($schema->getIndexes('access_user_roles'), 'columns'));
        self::assertContains(['permission_id'], array_column($schema->getIndexes('access_role_permissions'), 'columns'));
    }

    public function test_package_width_counters_round_trip_and_revocation_can_reach_the_maximum(): void
    {
        $version = PHP_INT_MAX;
        $before = PHP_INT_MAX - 1;
        $id = $this->seedSession($this->target);
        $this->primary->table('access_users')->where('id', $this->actor->toString())->update([
            'authentication_version'            => $version,
            'authentication_authority_revision' => $version - 1,
            'authorization_assignment_revision' => $version - 2,
            'email_change_reservation_revision' => $version - 3,
            'canonical_email_revision'          => $version - 4
        ]);
        $this->primary->table('access_refresh_sessions')->where('id', $this->actorSession->toString())
            ->update(['authentication_version' => $version]);
        $this->primary->table('access_refresh_sessions')->where('id', $id->toString())->update(['revision' => $before]);
        $user = new EloquentUserRepository($this->other, new EloquentRoleRepository($this->other))->getById($this->actor);
        self::assertSame([$version, $version - 1, $version - 2, $version - 3, $version - 4], [
            $user->getAuthenticationVersion(), $user->getAuthenticationAuthorityRevision(), $user->getAuthorizationAssignmentRevision(),
            $user->getEmailChangeReservationRevision(), $user->getCanonicalEmailRevision()
        ]);
        $sessions = new EloquentRefreshSessionRepository($this->other);
        self::assertSame($version, $sessions->getById($this->actorSession)->getAuthenticationVersion());
        self::assertSame($before, $sessions->getById($id)->getRevision());
        $reason = "Ligne 1\nRaison avec tabulation\t雪";

        $this->entry($this->primary, claimedVersion: $version)->revoke($this->target, $id, SessionRevocationReason::fromString($reason));

        $this->assertCommitted($id, $before, $reason);
    }

    public function test_reason_that_jsonb_cannot_store_rolls_back_with_reason_free_diagnostics(): void
    {
        $id = $this->seedSession($this->target);
        $entry = $this->entry($this->primary);
        $this->primary->enableQueryLog();
        try {
            $entry->revoke($this->target, $id, SessionRevocationReason::fromString(self::REASON."\0suffix"));
            self::fail('The revocation committed without a storable audit reason.');
        } catch (RuntimeException $failure) {
            self::assertSame('Restricted audit could not be recorded.', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
        $queries = $this->primary->getQueryLog();
        self::assertStringNotContainsString(self::REASON, json_encode($queries, JSON_THROW_ON_ERROR));
        self::assertMatchesRegularExpression('/\bupdate\b.*\baccess_refresh_sessions\b/i', implode(' ', array_column($queries, 'query')));
        $session = new EloquentRefreshSessionRepository($this->other)->getById($id);
        self::assertFalse($session->isRevoked());
        self::assertSame(0, $session->getRevision());
        self::assertSame(0, $this->other->table('access_restricted_audit')->count());
        self::assertSame([], $this->events);
    }

    public function test_list_counts_only_usable_target_sessions_with_stable_ties_and_empty_pages(): void
    {
        $this->seedSession($this->target, revoked: true);
        $this->seedSession($this->target, expired: true);
        $ids = [$this->seedSession($this->target)->toString(), $this->seedSession($this->target)->toString()];
        sort($ids);
        $entry = $this->entry($this->primary);
        foreach ([1, 2, 3] as $page) {
            $result = $entry->list($this->target, new Pagination($page, 1));
            self::assertSame(2, $result->totalRecords());
            self::assertSame(isset($ids[$page - 1]) ? [$ids[$page - 1]] : [], array_map(static fn ($view): string => $view->getSessionId()->toString(), $result->records()->toArray()));
        }
        $empty = $entry->list($this->user('empty'), new Pagination(1, 1));
        self::assertSame(0, $empty->totalRecords());
        self::assertTrue($empty->isEmpty());
        self::assertSame(['session_id', 'user_id', 'created_at', 'last_activity_at', 'idle_expires_at', 'absolute_expires_at', 'remembered', 'current'], array_keys($entry->list($this->target, new Pagination(1, 1))->records()->toArray()[0]->toArray()));
        self::assertSame([], $this->events);
    }

    public function test_wrong_owner_leaves_no_effect_and_invalid_current_authority_cannot_list(): void
    {
        $entry = $this->entry($this->primary);
        $wrong = $this->seedSession($this->user('wrong'));
        self::assertSame(0, $entry->list($this->target, new Pagination(1, 1))->totalRecords());
        try {
            $entry->revoke($this->target, $wrong, $this->reason());
            self::fail('Wrong owner was accepted.');
        } catch (StateConflict) {
            self::assertSame(0, $this->failures);
        }
        self::assertSame(0, new EloquentRefreshSessionRepository($this->other)->getById($wrong)->getRevision());
        self::assertSame(0, $this->other->table('access_restricted_audit')->count());
        self::assertSame([], $this->events);
        $this->other->table('access_refresh_sessions')->where('id', $this->actorSession->toString())->update(['revoked' => true]);
        $this->expectException(AuthenticationRequired::class);
        $entry->list($this->target, new Pagination(1, 1));
    }

    public function test_stale_authority_version_denies_admission(): void
    {
        $entry = $this->entry($this->primary, claimedVersion: 4);
        $this->expectException(AuthenticationRequired::class);
        $entry->list($this->target, new Pagination(1, 1));
    }

    public function test_grant_removed_after_admission_affects_only_the_next_invocation(): void
    {
        $id = $this->seedSession($this->target);
        $later = $this->seedSession($this->target);
        $this->afterTargetRead($id, function (): void {
            $this->other->transaction(function (): void {
                $this->other->table('access_role_permissions')->where('permission_id', function ($query): void {
                    $query->select('id')->from('access_permissions')->where('name', 'DELETE_SESSIONS');
                })->delete();
                $this->other->table('access_roles')->where('id', $this->role->getId()->toString())->increment('revision');
            });
        });
        $entry = $this->entry($this->primary);
        $entry->revoke($this->target, $id, $this->reason());
        try {
            $entry->revoke($this->target, $later, $this->reason());
            self::fail('Removed grant survived a later admission.');
        } catch (PermissionDenied) {
            self::assertFalse(new EloquentRefreshSessionRepository($this->other)->getById($later)->isRevoked());
        }
        self::assertSame(1, $this->other->table('access_restricted_audit')->count());
        self::assertCount(1, $this->events);
    }

    public function test_competing_handler_with_the_same_predecessor_loses_without_effect(): void
    {
        $id = $this->seedSession($this->target);
        self::assertNotSame($this->primary->selectOne('select pg_backend_pid() as pid')->pid, $this->other->selectOne('select pg_backend_pid() as pid')->pid);
        $winner = $this->entry($this->other);
        $loser = $this->entry($this->primary);
        $this->afterTargetRead($id, fn () => $winner->revoke($this->target, $id, $this->reason()));
        try {
            $loser->revoke($this->target, $id, $this->reason());
            self::fail('A stale replacement won.');
        } catch (StateConflict) {
            self::assertTrue(new EloquentRefreshSessionRepository($this->other)->getById($id)->isRevoked());
        }
        $this->assertCommitted($id);
    }

    public function test_restricted_audit_failure_rolls_back_and_redacts_database_diagnostics(): void
    {
        $id = $this->seedSession($this->target);
        $this->primary->unprepared(<<<'SQL'
            create function refuse_proof_audit() returns trigger language plpgsql as $$
            begin
                raise exception 'Fixture refuses audit';
            end;
            $$;
            create trigger refuse_proof_audit after insert on access_restricted_audit
            for each row execute function refuse_proof_audit();
            SQL);
        $this->primary->enableQueryLog();
        try {
            $this->entry($this->primary)->revoke($this->target, $id, $this->reason());
            self::fail('The audit constraint did not abort revocation.');
        } catch (RuntimeException $failure) {
            self::assertSame('Restricted audit could not be recorded.', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
        self::assertStringNotContainsString(self::REASON, json_encode($this->primary->getQueryLog(), JSON_THROW_ON_ERROR));
        self::assertSame(0, new EloquentRefreshSessionRepository($this->other)->getById($id)->getRevision());
        self::assertSame(0, $this->other->table('access_restricted_audit')->count());
        self::assertSame([], $this->events);
    }

    public function test_post_commit_publication_failure_does_not_undo_durable_revocation(): void
    {
        $id = $this->seedSession($this->target);
        $this->primary->enableQueryLog();
        try {
            $this->entry($this->primary, failPublication: true)->revoke($this->target, $id, $this->reason());
            self::fail('The post-commit failure was not reported.');
        } catch (RuntimeException $failure) {
            self::assertSame('Event dispatch failed in 1 handler(s).', $failure->getMessage());
            self::assertSame(1, $this->failures);
        }
        self::assertStringNotContainsString(self::REASON, json_encode($this->primary->getQueryLog(), JSON_THROW_ON_ERROR));
        $this->assertCommitted($id);
    }

    public function test_an_outer_transaction_is_refused_without_a_write(): void
    {
        $id = $this->seedSession($this->target);
        $this->primary->beginTransaction();
        try {
            $this->entry($this->primary)->revoke($this->target, $id, $this->reason());
            self::fail('The handler ran inside an outer transaction.');
        } catch (LogicException $failure) {
            self::assertSame('Nested transactional execution is not supported.', $failure->getMessage());
        } finally {
            $this->primary->rollBack();
        }
        self::assertSame(0, new EloquentRefreshSessionRepository($this->other)->getById($id)->getRevision());
        self::assertSame(0, $this->other->table('access_restricted_audit')->count());
        self::assertSame([], $this->events);
    }

    #[DataProvider('integrityCases')]
    public function test_schema_refuses_inconsistent_authority(string $record, string $sqlState): void
    {
        $session = $this->seedSession($this->target);
        $digest = $this->primary->table('access_session_digests')->where('session_id', $session->toString())->value('digest');
        $user = (array) $this->primary->table('access_users')->where('id', $this->actor->toString())->first();
        unset($user['canonical_email']);
        $payload = match ($record) {
            'duplicate email' => ['access_users', ['id' => UserId::generate()->toString(), 'email' => 'ACTOR@example.test'] + $user],
            'duplicate role name' => ['access_roles', ['id' => UserId::generate()->toString()] + (array) $this->primary->table('access_roles')->first()],
            'duplicate permission name' => ['access_permissions', ['id' => UserId::generate()->toString()] + (array) $this->primary->table('access_permissions')->first()],
            'duplicate assignment' => ['access_user_roles', ['user_id' => $this->actor->toString(), 'role_id' => $this->role->getId()->toString()]],
            'missing role' => ['access_user_roles', ['user_id' => $this->target->toString(), 'role_id' => UserId::generate()->toString()]],
            'missing permission' => ['access_role_permissions', ['role_id' => $this->role->getId()->toString(), 'permission_id' => UserId::generate()->toString()]],
            'missing owner' => ['access_refresh_sessions', ['id' => RefreshSessionId::generate()->toString(), 'user_id' => UserId::generate()->toString()] + (array) $this->primary->table('access_refresh_sessions')->first()],
            'duplicate digest across states' => ['access_session_digests', ['session_id' => $this->actorSession->toString(), 'digest' => $digest, 'history_ordinal' => 0]],
            'second current digest' => ['access_session_digests', ['session_id' => $session->toString(), 'digest' => self::credential()->digest()]],
        };
        try {
            $this->other->table($payload[0])->insert($payload[1]);
            self::fail('Inconsistent authority passed a storage constraint.');
        } catch (QueryException $failure) {
            self::assertSame($sqlState, (string) $failure->getCode());
        }
    }

    public static function integrityCases(): iterable
    {
        foreach (['duplicate email', 'duplicate role name', 'duplicate permission name', 'duplicate assignment', 'duplicate digest across states', 'second current digest'] as $case) {
            yield $case => [$case, '23505'];
        }
        foreach (['missing owner', 'missing role', 'missing permission'] as $case) {
            yield $case => [$case, '23503'];
        }
    }

    private function entry(Connection $connection, bool $failPublication = false, int $claimedVersion = 3): TrustedAdminSessionCalls
    {
        $auth = self::createStub(AuthenticationContextProvider::class);
        $auth->method('getAuthenticationContext')->willReturn(new AuthenticationContext($this->actor, $this->actorSession, $claimedVersion));
        $clock = self::createStub(Clock::class);
        $clock->method('now')->willReturn($this->now);
        $events = new SimpleEventDispatcher();
        $events->addHandler(ClassName::underscore(AllEvents::class), function (EventMessage $message) use ($connection, $failPublication): void {
            $event = $message->payload();
            if ($event instanceof CommandFailedEvent) {
                $this->failures++;

                return;
            }
            self::assertInstanceOf(RefreshSessionRevoked::class, $event);
            self::assertSame(0, $connection->transactionLevel());
            $observer = $connection === $this->primary ? $this->other : $this->primary;
            self::assertSame(1, $observer->table('access_restricted_audit')->count());
            self::assertTrue(new EloquentRefreshSessionRepository($observer)->getById($event->getRefreshSessionId())->isRevoked());
            $this->events[] = $event;
            if ($failPublication) {
                throw new RuntimeException('Fixture publisher unavailable.');
            }
        });
        $configure = function () use ($connection, $auth, $clock, $events): void {
            $this->app->instance(Connection::class, $connection);
            $this->app->instance('db.connection', $connection);
            $this->app->forgetInstance(TransactionalUnitOfWork::class);
            $this->app->instance(AuthenticationContextProvider::class, $auth);
            $this->app->instance(Clock::class, $clock);
            $this->app->instance(EventDispatcher::class, $events);
        };
        $configure();

        return new TrustedAdminSessionCalls(
            $this->app->make(AdminSessionAdmission::class),
            $this->app->make(SessionOperationAuthorization::LIST),
            $this->app->make(SessionOperationAuthorization::REVOKE),
            $this->app->make(QueryBus::class),
            $this->app->make(CommandBus::class),
            $configure
        );
    }

    private function assertCommitted(RefreshSessionId $id, int $before = 0, string $reason = self::REASON): void
    {
        $after = $before + 1;
        self::assertSame($after, new EloquentRefreshSessionRepository($this->other)->getById($id)->getRevision());
        self::assertSame(1, $this->other->table('access_restricted_audit')->count());
        $row = $this->other->table('access_restricted_audit')->first();
        $evidence = AuditEvidence::fromArray(json_decode($row->evidence, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($row->id, $evidence->getId()->toString());
        self::assertSame(AuditAction::SESSION_ADMINISTRATIVELY_REVOKED, $evidence->action());
        self::assertEquals($this->actor, $evidence->actorId());
        self::assertEquals($this->target, $evidence->getSubject()->getId());
        self::assertEquals($this->now, $evidence->getOccurredAt());
        self::assertNotNull($evidence->getCorrelation());
        self::assertSame(['session_id' => $id->toString(), 'before' => $before, 'after' => $after, 'reason' => $reason], $evidence->getFacts()->toArray());
        self::assertCount(1, $this->events);
        self::assertSame([
            'actor_id'           => $this->actor->toString(),
            'user_id'            => $this->target->toString(),
            'refresh_session_id' => $id->toString(),
            'revoked_at'         => $this->now->format(DATE_ATOM)
        ], $this->events[0]->toArray());
    }

    private function afterTargetRead(RefreshSessionId $id, callable $interleave): void
    {
        $pending = true;
        $this->primary->listen(function (QueryExecuted $event) use ($id, $interleave, &$pending): void {
            if (
                $pending && $this->primary->transactionLevel() === 1 && $event->connection === $this->primary
                && $event->bindings === [$id->toString()] && str_contains($event->sql, 'access_refresh_sessions')
            ) {
                $pending = false;
                self::assertSame(1, $this->primary->transactionLevel());
                $interleave();
            }
        });
    }

    private function user(string $name, bool $admin = false): UserId
    {
        $id = UserId::generate();
        $this->primary->table('access_users')->insert([
            'id'                                => $id->toString(),
            'email'                             => $name.'@example.test',
            'state'                             => UserState::ACTIVE->value,
            'password_hash'                     => password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT, ['cost' => 4]),
            'pending_email'                     => 'pending-'.$name.'@example.test',
            'authentication_version'            => 3,
            'authentication_authority_revision' => 4,
            'authorization_assignment_revision' => 5,
            'email_change_reservation_revision' => 6,
            'canonical_email_revision'          => 7,
            'created_at'                        => $this->now->format('Y-m-d H:i:s.uP'),
            'updated_at'                        => $this->now->modify('+1 second')->format('Y-m-d H:i:s.uP')
        ]);
        if ($admin) {
            $this->primary->table('access_user_roles')->insert(['user_id' => $id->toString(), 'role_id' => $this->role->getId()->toString()]);
        }

        return $id;
    }

    /** @param list<RefreshCredential> $history */
    private function seedSession(UserId $owner, bool $revoked = false, bool $expired = false, ?RefreshCredential $credential = null, array $history = []): RefreshSessionId
    {
        $id = RefreshSessionId::generate();
        $created = $this->now->modify('-1 hour')->format('Y-m-d H:i:s.uP');
        $rotated = $history === [] ? null : $this->now->format('Y-m-d H:i:s.uP');
        $this->primary->table('access_refresh_sessions')->insert([
            'id'                     => $id->toString(),
            'user_id'                => $owner->toString(),
            'created_at'             => $created,
            'last_activity_at'       => $rotated ?? $created,
            'rotated_at'             => $rotated,
            'idle_expires_at'        => $this->now->modify($expired ? '+0 seconds' : '+1 day')->format('Y-m-d H:i:s.uP'),
            'absolute_expires_at'    => $this->now->modify('+2 days')->format('Y-m-d H:i:s.uP'),
            'authentication_version' => 3,
            'remembered'             => true,
            'revoked'                => $revoked,
            'revision'               => count($history)
        ]);
        $this->primary->table('access_session_digests')->insert(['session_id' => $id->toString(), 'digest' => ($credential ?? self::credential())->digest()]);
        foreach ($history as $ordinal => $used) {
            $this->primary->table('access_session_digests')->insert(['session_id' => $id->toString(), 'digest' => $used->digest(), 'history_ordinal' => $ordinal]);
        }

        return $id;
    }

    private static function credential(): RefreshCredential
    {
        return RefreshCredential::fromString(bin2hex(random_bytes(32)));
    }

    private function reason(): SessionRevocationReason
    {
        return SessionRevocationReason::fromString('  '.self::REASON.'  ');
    }
}
