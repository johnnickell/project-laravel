<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Users\Sessions\ListAdminSessionsAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\RevokeAdminSessionAction;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\ListAdminSessionsResponder;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\RevokeAdminSessionResponder;
use DateTimeImmutable;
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
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class AdminSessionActionTest extends TestCase
{
    public function test_list_dispatches_the_admitted_query_and_maps_only_the_public_row(): void
    {
        $actor = UserId::generate();
        $target = UserId::generate();
        $sessionId = RefreshSessionId::generate();
        $request = Request::create('/');
        $query = new ListActiveSessions($actor, $target, RefreshSessionId::generate(), Pagination::strict(2, 5));
        $request->attributes->set(ListActiveSessions::class, $query);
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
        $bus->expects(self::once())->method('fetch')->with(self::identicalTo($query))->willReturn(ResultSet::strict(2, 5, 6, $records));

        $response = new ListAdminSessionsAction($bus, new ListAdminSessionsResponder())->handle($request);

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

    public function test_revocation_dispatch_has_no_audit_data_in_the_response(): void
    {
        [$request, $command] = self::revocation();
        $bus = self::createMock(CommandBus::class);
        $bus->expects(self::once())->method('execute')->with(self::identicalTo($command));

        $response = new RevokeAdminSessionAction($bus, new RevokeAdminSessionResponder())->handle($request);

        self::assertSame(['status' => 'success', 'data' => null], $response->getData(true));
    }

    public function test_revocation_of_an_unavailable_session_reports_a_generic_conflict(): void
    {
        [$request, $command] = self::revocation();
        $bus = self::createMock(CommandBus::class);
        $bus->expects(self::once())->method('execute')->with(self::identicalTo($command))->willThrowException(new ResourceNotFound());

        $this->expectException(StateConflict::class);
        new RevokeAdminSessionAction($bus, new RevokeAdminSessionResponder())->handle($request);
    }

    private static function revocation(): array
    {
        $command = new RevokeSession(
            UserId::generate(),
            RefreshSessionId::generate(),
            RefreshSessionId::generate(),
            SessionRevocationReason::fromString('Retired device')
        );
        $request = Request::create('/');
        $request->attributes->set(RevokeSession::class, $command);

        return [$request, $command];
    }
}
