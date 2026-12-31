<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionUserMissing;
use App\Application\AccessControl\Admission\RefreshSession\AdmittedSessionOperation;
use Closure;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContext;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Event\RefreshSessionRevoked;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Messaging\Event\CommandFailedEvent;
use Fight\Common\Domain\Repository\Pagination;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\AdminSessionFixture;

final class AdminSessionAdmissionTest extends TestCase
{
    private AdminSessionFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new AdminSessionFixture(self::createStub(...));
    }

    public function test_read_grant_returns_only_the_safe_target_page_and_cannot_revoke(): void
    {
        $actor = $this->fixture->user('reader', admin: true);
        $this->fixture->authenticate($actor, $this->fixture->session($actor));
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $this->fixture->grant($this->fixture->managedPermission('READ_SESSIONS'));
        $transaction = $this->createMock(TransactionalUnitOfWork::class);
        $transaction->expects($this->never())->method('commitTransactional');
        $events = $this->createMock(EventDispatcher::class);
        $events->expects($this->never())->method('trigger');
        $entry = $this->fixture->entry($transaction, $events);

        $page = $entry->list($target->getId(), new Pagination(1, 5));

        self::assertSame(1, $page->totalRecords());
        [$view] = $page->records()->toArray();
        self::assertSame($session->getId(), $view->getSessionId());
        self::assertFalse($view->isCurrent());
        self::assertSame([
            'session_id', 'user_id', 'created_at', 'last_activity_at', 'idle_expires_at', 'absolute_expires_at',
            'remembered', 'current'
        ], array_keys($view->toArray()));
        $this->denies(fn () => $entry->revoke($target->getId(), $session->getId(), $this->reason()));
        self::assertSame($session, $this->fixture->sessions[$session->getId()->toString()]);
    }

    public function test_absent_authentication_cannot_revoke_an_active_target_session(): void
    {
        $this->fixture->grant($this->fixture->managedPermission('DELETE_SESSIONS'));
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $events = $this->createMock(EventDispatcher::class);
        $events->expects($this->never())->method('trigger');
        $entry = $this->fixture->entry($this->transaction(), $events);

        try {
            $entry->revoke($target->getId(), $session->getId(), $this->reason());
            self::fail('Absent authentication permitted revocation.');
        } catch (AuthenticationRequired) {
            self::assertSame($session, $this->fixture->sessions[$session->getId()->toString()]);
            self::assertSame(0, $this->fixture->writes);
        }
    }

    #[TestWith(['absent'])]
    #[TestWith(['stale'])]
    #[TestWith(['revoked'])]
    public function test_invalid_authentication_produces_no_protected_page(string $authority): void
    {
        $actor = $this->fixture->user('reader', admin: true);
        $session = $this->fixture->session($actor);
        $this->fixture->grant($this->fixture->managedPermission('READ_SESSIONS'));
        if ($authority === 'stale') {
            $this->fixture->identity = new AuthenticationContext($actor->getId(), $session->getId(), $actor->getAuthenticationVersion() + 1);
        } elseif ($authority === 'revoked') {
            $this->fixture->authenticate($actor, $session);
            $this->fixture->sessions[$session->getId()->toString()] = $session->revoke();
        }
        $target = $this->fixture->user('target');
        $entry = $this->fixture->entry(self::createStub(TransactionalUnitOfWork::class), self::createStub(EventDispatcher::class));

        try {
            $entry->list($target->getId(), new Pagination(1, 5));
            self::fail('Invalid authentication yielded a page.');
        } catch (AuthenticationRequired) {
            self::assertSame(0, $this->fixture->pageReads);
        }
    }

    public function test_unclassified_operation_is_a_configuration_fault(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A target permission declaration is required.');

        $this->fixture->admission->admit('unclassified', UserId::generate());
    }

    public function test_same_named_custom_permission_is_not_managed_policy(): void
    {
        $actor = $this->fixture->user('reader', admin: true);
        $this->fixture->authenticate($actor, $this->fixture->session($actor));
        $this->fixture->grant(Permission::define(PermissionId::generate(), PermissionName::fromString('READ_SESSIONS'), $this->fixture->now));
        $target = $this->fixture->user('target');
        $entry = $this->fixture->entry(self::createStub(TransactionalUnitOfWork::class), self::createStub(EventDispatcher::class));

        try {
            $entry->list($target->getId(), new Pagination(1, 5));
            self::fail('A same-named custom permission yielded a page.');
        } catch (LogicException) {
            self::assertSame(0, $this->fixture->pageReads);
        }
    }

    public function test_missing_user_and_self_are_refused_without_a_page_or_mutation(): void
    {
        $actor = $this->fixture->user('admin', admin: true);
        $session = $this->fixture->session($actor);
        $this->fixture->authenticate($actor, $session);
        $this->fixture->grant($this->fixture->managedPermission('READ_SESSIONS'), $this->fixture->managedPermission('DELETE_SESSIONS'));
        $entry = $this->fixture->entry(self::createStub(TransactionalUnitOfWork::class), self::createStub(EventDispatcher::class));

        foreach ([$actor->getId(), UserId::generate()] as $target) {
            $this->denies(fn () => $entry->list($target, new Pagination(1, 5)));
            $this->denies(fn () => $entry->revoke($target, $session->getId(), $this->reason()));
        }
        self::assertSame(0, $this->fixture->pageReads);
        self::assertSame(0, $this->fixture->writes);
    }

    public function test_entry_owner_check_rejects_another_user_actor_and_absent_sessions_without_disclosure(): void
    {
        $actor = $this->fixture->user('admin', admin: true);
        $this->fixture->authenticate($actor, $this->fixture->session($actor));
        $actorSession = $this->fixture->session($actor);
        $otherSession = $this->fixture->session($this->fixture->user('other'));
        $target = $this->fixture->user('target');
        $this->fixture->grant($this->fixture->managedPermission('DELETE_SESSIONS'));
        $events = $this->createMock(EventDispatcher::class);
        $events->expects($this->never())->method('trigger');
        $entry = $this->fixture->entry($this->transaction(), $events);

        foreach ([$actorSession->getId(), $otherSession->getId(), RefreshSessionId::generate()] as $sessionId) {
            try {
                $entry->revoke($target->getId(), $sessionId, $this->reason());
                self::fail('A session outside the route owner reached dispatch.');
            } catch (StateConflict) {
                self::assertSame(0, $this->fixture->writes);
            }
        }
        self::assertSame(0, $this->fixture->writes);
    }

    public function test_revocation_writes_the_bound_session_and_publishes_only_the_safe_fact(): void
    {
        $actor = $this->fixture->user('admin', admin: true);
        $this->fixture->authenticate($actor, $this->fixture->session($actor));
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $this->fixture->grant($this->fixture->managedPermission('DELETE_SESSIONS'));
        $transaction = $this->transaction();
        $events = $this->createMock(EventDispatcher::class);
        $events->expects($this->once())->method('trigger')->with($this->callback(
            static fn (RefreshSessionRevoked $event): bool => $event->getRefreshSessionId()->equals($session->getId())
        ));
        $entry = $this->fixture->entry($transaction, $events);

        $entry->revoke($target->getId(), $session->getId(), $this->reason());

        self::assertTrue($this->fixture->sessions[$session->getId()->toString()]->isRevoked());
    }

    public function test_a_lost_session_revision_does_not_publish_success(): void
    {
        $actor = $this->fixture->user('admin', admin: true);
        $this->fixture->authenticate($actor, $this->fixture->session($actor));
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $this->fixture->grant($this->fixture->managedPermission('DELETE_SESSIONS'));
        $this->fixture->rejectReplacement = true;
        $events = $this->createMock(EventDispatcher::class);
        $events->expects($this->once())->method('trigger')->with(self::isInstanceOf(CommandFailedEvent::class));
        $entry = $this->fixture->entry($this->transaction(), $events);

        try {
            $entry->revoke($target->getId(), $session->getId(), $this->reason());
            self::fail('A lost revision was reported as a successful revocation.');
        } catch (StateConflict) {
            self::assertSame($session, $this->fixture->sessions[$session->getId()->toString()]);
        }
    }

    public function test_post_commit_delivery_failure_is_not_rewritten_as_a_pre_commit_refusal(): void
    {
        $actor = $this->fixture->user('admin', admin: true);
        $this->fixture->authenticate($actor, $this->fixture->session($actor));
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $this->fixture->grant($this->fixture->managedPermission('DELETE_SESSIONS'));
        $failure = new PermissionDenied('Event delivery was refused by its own boundary.');
        $events = self::createStub(EventDispatcher::class);
        $events->method('trigger')->willThrowException($failure);
        $entry = $this->fixture->entry($this->transaction(), $events);

        try {
            $entry->revoke($target->getId(), $session->getId(), $this->reason());
            self::fail('The post-commit failure was swallowed.');
        } catch (PermissionDenied $exception) {
            self::assertSame($failure, $exception);
            self::assertTrue($this->fixture->sessions[$session->getId()->toString()]->isRevoked());
        }
    }

    public function test_transaction_fault_is_reported_once_without_replacing_it(): void
    {
        $actor = $this->fixture->user('admin', admin: true);
        $this->fixture->authenticate($actor, $this->fixture->session($actor));
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $this->fixture->grant($this->fixture->managedPermission('DELETE_SESSIONS'));
        $transaction = self::createStub(TransactionalUnitOfWork::class);
        $failure = new RuntimeException('Storage unavailable.');
        $transaction->method('commitTransactional')->willThrowException($failure);
        $events = $this->createMock(EventDispatcher::class);
        $events->expects($this->once())->method('trigger')->with(self::isInstanceOf(CommandFailedEvent::class));
        $entry = $this->fixture->entry($transaction, $events);

        try {
            $entry->revoke($target->getId(), $session->getId(), $this->reason());
            self::fail('Storage failure was swallowed.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
            self::assertSame(0, $this->fixture->writes);
        }
    }

    public function test_inconsistent_target_identity_is_a_storage_contract_fault(): void
    {
        $actor = $this->fixture->user('admin', admin: true);
        $this->fixture->authenticate($actor, $this->fixture->session($actor));
        $this->fixture->grant($this->fixture->managedPermission('READ_SESSIONS'));
        $target = UserId::generate();
        $this->fixture->users[$target->toString()] = $this->fixture->user('unrelated');
        $entry = $this->fixture->entry($this->transaction(), self::createStub(EventDispatcher::class));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The User repository returned a different target identity.');

        $entry->list($target, new Pagination(1, 5));
    }

    public function test_admission_returns_identity_data_only(): void
    {
        $actor = $this->fixture->user('reader', admin: true);
        $session = $this->fixture->session($actor);
        $this->fixture->authenticate($actor, $session);
        $this->fixture->grant($this->fixture->managedPermission('READ_SESSIONS'));
        $target = $this->fixture->user('target')->getId();

        self::assertSame(
            ['actor' => $actor->getId(), 'currentSession' => $session->getId()],
            $this->fixture->admission->admit(ListActiveSessions::class, $target)
        );
    }

    public function test_consumed_scope_cannot_authorize_another_handler_call(): void
    {
        $admitted = new AdmittedSessionOperation();
        $actor = UserId::generate();
        $this->expectException(SessionAdministrationAuthorizationException::class);
        $admitted->run(ListActiveSessions::class, $actor, static function () use ($admitted, $actor): void {
            $admitted->assertAllowed(ListActiveSessions::class, $actor);
            $admitted->assertAllowed(ListActiveSessions::class, $actor);
        });
    }

    public function test_entry_admission_selects_the_actor_and_current_session_without_dispatch(): void
    {
        $actor = $this->fixture->user('reader', admin: true);
        $session = $this->fixture->session($actor);
        $this->fixture->authenticate($actor, $session);
        $this->fixture->grant($this->fixture->managedPermission(AdminSessionAdmission::READ));
        $target = $this->fixture->user('target');

        self::assertSame([
            'actor'          => $actor->getId(),
            'currentSession' => $session->getId()
        ], $this->fixture->admission->admit(ListActiveSessions::class, $target->getId()));
    }

    public function test_entry_admission_rejects_a_user_with_only_the_other_grant(): void
    {
        $actor = $this->fixture->user('reader', admin: true);
        $this->fixture->authenticate($actor, $this->fixture->session($actor));
        $this->fixture->grant($this->fixture->managedPermission(AdminSessionAdmission::READ));
        $target = $this->fixture->user('target');

        $this->expectException(PermissionDenied::class);
        $this->expectExceptionMessage('Session administration rejected.');
        $this->fixture->admission->admit(RevokeSession::class, $target->getId());
    }

    #[TestWith(['self', PermissionDenied::class])]
    #[TestWith(['missing', AdminSessionUserMissing::class])]
    #[TestWith(['wrong record', LogicException::class])]
    #[TestWith(['wrong grant', LogicException::class])]
    public function test_target_admission_requires_the_exact_grant_and_another_existing_user(string $outcome, string $exception): void
    {
        [$actor, $context] = $this->targetContext(AdminSessionAdmission::READ, $outcome !== 'wrong grant');
        $target = $this->fixture->user('target');
        $id = match ($outcome) {
            'self'                      => $actor,
            'missing', 'wrong record'   => UserId::generate(),
            default                     => $target->getId(),
        };
        if ($outcome === 'wrong record') {
            $this->fixture->users[$id->toString()] = $target;
        }

        $this->expectException($exception);
        $this->fixture->admission->admitTarget(ListActiveSessions::class, $id, $context);
    }

    public function test_target_admission_cannot_use_a_snapshot_for_the_other_operation(): void
    {
        [, $context] = $this->targetContext(AdminSessionAdmission::READ);
        $target = $this->fixture->user('target');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A matching admitted User operation is required.');
        $this->fixture->admission->admitTarget(RevokeSession::class, $target->getId(), $context);
    }

    public function test_revocation_scope_maps_the_selected_target_session(): void
    {
        [$actor, $context] = $this->targetContext(AdminSessionAdmission::REVOKE);
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);

        $command = $this->fixture->admission->admitRevocation($target->getId(), $session->getId(), $this->reason(), $context);

        self::assertSame($actor, $command->getActorId());
        self::assertSame($session->getId(), $command->getTargetSessionId());
    }

    public function test_revocation_scope_refuses_a_missing_session(): void
    {
        [, $context] = $this->targetContext(AdminSessionAdmission::REVOKE);
        $target = $this->fixture->user('target');

        $this->expectException(StateConflict::class);
        $this->fixture->admission->admitRevocation($target->getId(), RefreshSessionId::generate(), $this->reason(), $context);
    }

    private function targetContext(string $permission, bool $correctGrant = true): array
    {
        $definition = $this->fixture->managedPermission($permission);
        $this->fixture->grant($definition);
        $actor = UserId::generate();
        $grant = new PrincipalPermission($correctGrant ? $definition->getId() : PermissionId::generate(), $definition->getName());

        return [$actor, new SecurityContext(new AuthenticatedUserPrincipal($actor, RefreshSessionId::generate(), 1, [], [$grant]))];
    }

    private function transaction(): TransactionalUnitOfWork
    {
        $transaction = self::createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $operation): mixed => $operation());

        return $transaction;
    }

    private function denies(Closure $invoke): void
    {
        try {
            $invoke();
            self::fail('The operation should have been refused.');
        } catch (PermissionDenied $refusal) {
            self::assertSame('Session administration rejected.', $refusal->getMessage());
        }
    }

    private function reason(): SessionRevocationReason
    {
        return SessionRevocationReason::fromString('Restricted fixture reason');
    }
}
