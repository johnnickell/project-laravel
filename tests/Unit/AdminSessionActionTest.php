<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Users\Sessions\ListAdminSessionsAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\RevokeAdminSessionAction;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\ListAdminSessionsResponder;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\RevokeAdminSessionResponder;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\AdminSessionFixture;

final class AdminSessionActionTest extends TestCase
{
    private AdminSessionFixture $fixture;
    private UserId $actor;
    private RefreshSessionId $currentSession;

    protected function setUp(): void
    {
        $this->fixture = new AdminSessionFixture(self::createStub(...));
        $this->actor = UserId::generate();
        $this->currentSession = RefreshSessionId::generate();
    }

    public function test_list_dispatches_with_the_admitted_identity_and_maps_only_the_public_page(): void
    {
        $target = $this->fixture->user('target')->getId();
        $sessionId = RefreshSessionId::generate();
        $request = $this->admittedRequest($target, ['page' => '2', 'per_page' => '5']);
        $query = new ListActiveSessions($this->actor, $target, $this->currentSession, Pagination::strict(2, 5));
        $records = ArrayList::of(SessionView::class);
        $records->add(new SessionView(
            $sessionId,
            $target,
            new DateTimeImmutable('2026-10-24T12:00:00Z'),
            new DateTimeImmutable('2026-10-24T13:00:00Z'),
            new DateTimeImmutable('2026-10-25T13:00:00Z'),
            new DateTimeImmutable('2026-10-31T12:00:00Z'),
            true,
            false
        ));
        $bus = self::createMock(QueryBus::class);
        $bus->expects(self::once())->method('fetch')->with(self::equalTo($query))->willReturn(ResultSet::strict(2, 5, 6, $records));
        $action = new ListAdminSessionsAction(
            $bus,
            new ListAdminSessionsResponder(),
            $this->fixture->admission,
            $this->fixture->listAuthorization
        );

        $response = $action->handle($request);

        self::assertSame(['status' => 'success', 'data' => [
            'page'          => 2,
            'per_page'      => 5,
            'total_pages'   => 2,
            'total_records' => 6,
            'records'       => [[
                'session_id'          => $sessionId->toString(),
                'browser_family'      => 'Unknown',
                'device_class'        => 'unknown',
                'created_at'          => '2026-10-24T12:00:00+00:00',
                'last_activity_at'    => '2026-10-24T13:00:00+00:00',
                'idle_expires_at'     => '2026-10-25T13:00:00+00:00',
                'absolute_expires_at' => '2026-10-31T12:00:00+00:00',
                'remembered'          => true,
                'current'             => false
            ]]
        ]], $response->getData(true));
    }

    public function test_revocation_dispatches_the_selected_session_and_returns_no_audit_data(): void
    {
        $target = $this->fixture->user('target');
        $sessionId = $this->fixture->session($target)->getId();
        $request = $this->admittedRequest($target->getId(), ['reason' => '  Retired device  '], $sessionId);
        $command = new RevokeSession(
            $this->actor,
            $this->currentSession,
            $sessionId,
            SessionRevocationReason::fromString('Retired device')
        );
        $bus = self::createMock(CommandBus::class);
        $bus->expects(self::once())->method('execute')->with(self::equalTo($command));
        $action = new RevokeAdminSessionAction(
            $bus,
            new RevokeAdminSessionResponder(),
            $this->fixture->admission,
            $this->fixture->revokeAuthorization
        );

        $response = $action->handle($request);

        self::assertSame(['status' => 'success', 'data' => null], $response->getData(true));
    }

    #[TestWith(['user'], 'missing target User')]
    #[TestWith(['session'], 'missing target session')]
    #[TestWith(['handler'], 'session no longer available at dispatch')]
    public function test_revocation_of_an_unavailable_session_reports_a_generic_conflict(string $unavailable): void
    {
        $target = $this->fixture->user('target');
        $targetId = $unavailable === 'user' ? UserId::generate() : $target->getId();
        $sessionId = $unavailable === 'session' ? RefreshSessionId::generate() : $this->fixture->session($target)->getId();
        $request = $this->admittedRequest($targetId, ['reason' => 'Retired device'], $sessionId);
        $bus = self::createMock(CommandBus::class);
        if ($unavailable === 'handler') {
            $bus->expects(self::once())->method('execute')->willThrowException(new ResourceNotFound('Session no longer available.'));
        } else {
            $bus->expects(self::never())->method('execute');
        }
        $action = new RevokeAdminSessionAction(
            $bus,
            new RevokeAdminSessionResponder(),
            $this->fixture->admission,
            $this->fixture->revokeAuthorization
        );

        try {
            $action->handle($request);
            self::fail('An unavailable target session was reported as revoked.');
        } catch (StateConflict $conflict) {
            self::assertSame('', $conflict->getMessage());
        }
    }

    /** @param array<string, string> $fields */
    private function admittedRequest(UserId $target, array $fields, ?RefreshSessionId $session = null): Request
    {
        $method = $session === null ? 'GET' : 'DELETE';
        $action = ($session === null ? ListAdminSessionsAction::class : RevokeAdminSessionAction::class).'@handle';
        $permission = $this->fixture->managedPermission($session === null ? AdminSessionAdmission::READ : AdminSessionAdmission::REVOKE);
        $this->fixture->grant($permission);
        $principal = new AuthenticatedUserPrincipal($this->actor, $this->currentSession, 1, [], [
            new PrincipalPermission($permission->getId(), $permission->getName())
        ]);
        $request = Request::create('/users/'.$target->toString().'/sessions'.($session === null ? '' : '/'.$session->toString()), $method);
        $route = new Route($method, '/users/{userId}/sessions'.($session === null ? '' : '/{sessionId}'), ['uses' => $action])->bind($request);
        $request->setRouteResolver(static fn (): Route => $route);
        $request->attributes->set(ApplicationData::class, new ApplicationData($fields));
        $request->attributes->set(SecurityContext::class, new SecurityContext($principal));

        return $request;
    }
}
