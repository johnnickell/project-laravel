<?php

declare(strict_types=1);

namespace Tests\Integration;

use Fight\AccessControl\Domain\AccessControl\RefreshSession\Event\RefreshSessionRevoked;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Messaging\Event\AllEvents;
use Fight\Common\Domain\Messaging\Event\EventMessage;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Utility\ClassName;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminSessionFixture;
use Tests\TestCase;

final class AdminSessionHandlersTest extends TestCase
{
    public function test_one_admission_survives_grant_removal_but_the_reused_entry_does_not_retain_authority(): void
    {
        $fixture = new AdminSessionFixture(self::createStub(...));
        $actor = $fixture->user('first-admin', admin: true);
        $actorSession = $fixture->session($actor);
        $target = $fixture->user('target');
        $session = $fixture->session($target);
        $fixture->authenticate($actor, $actorSession);
        $delete = $fixture->managedPermission('DELETE_SESSIONS');
        $fixture->grant($delete);
        $transaction = self::createStub(TransactionalUnitOfWork::class);
        $unitOfWork = $this->app->make(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(
            static fn (callable $work): mixed => $unitOfWork->commitTransactional(static function () use ($work, $fixture): mixed {
                $fixture->grant();

                return $work();
            })
        );
        $events = new SimpleEventDispatcher();
        $observed = [];
        $events->addHandler(ClassName::underscore(AllEvents::class), static function (EventMessage $event) use (&$observed): void {
            self::assertSame(0, DB::transactionLevel());
            $observed[] = $event->payload();
        });
        $entry = $fixture->entry($transaction, $events);
        $reason = SessionRevocationReason::fromString('Restricted fixture reason');

        try {
            $entry->list($target->getId(), new Pagination(1, 5));
            self::fail('A delete-only grant yielded a page.');
        } catch (PermissionDenied) {
            self::assertSame(0, $fixture->pageReads);
        }
        $entry->revoke($target->getId(), $session->getId(), $reason);

        $stored = $fixture->sessions[$session->getId()->toString()];
        self::assertTrue($stored->isRevoked());
        self::assertSame($session->getRevision() + 1, $stored->getRevision());
        self::assertCount(1, $observed);
        self::assertInstanceOf(RefreshSessionRevoked::class, $observed[0]);
        self::assertSame([
            'actor_id'           => $actor->getId()->toString(),
            'user_id'            => $target->getId()->toString(),
            'refresh_session_id' => $session->getId()->toString(),
            'revoked_at'         => $fixture->now->format(DATE_ATOM)
        ], $observed[0]->toArray());

        $secondTarget = $fixture->user('other-target');
        $nextSession = $fixture->session($secondTarget);
        try {
            $entry->revoke($secondTarget->getId(), $nextSession->getId(), $reason);
            self::fail('An old grant survived admission of the next invocation.');
        } catch (PermissionDenied) {
            self::assertSame($nextSession, $fixture->sessions[$nextSession->getId()->toString()]);
        }
        $fixture->grant($delete);
        $nextActor = $fixture->user('second-admin', admin: true);
        $fixture->authenticate($nextActor, $fixture->session($nextActor));
        $entry->revoke($secondTarget->getId(), $nextSession->getId(), $reason);
        self::assertSame($nextActor->getId(), $observed[1]->getActorId());
        self::assertSame($secondTarget->getId(), $observed[1]->getUserId());
        self::assertTrue($fixture->sessions[$nextSession->getId()->toString()]->isRevoked());

        $fixture->identity = null;
        try {
            $entry->revoke($target->getId(), $session->getId(), $reason);
            self::fail('A previous identity authorized an unauthenticated invocation.');
        } catch (AuthenticationRequired) {
            self::assertSame(2, $fixture->writes);
            self::assertCount(2, $observed);
        }
    }
}
