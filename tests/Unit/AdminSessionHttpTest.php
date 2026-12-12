<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Users\Sessions\ListAdminSessionsAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\RevokeAdminSessionAction;
use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\ValidateRevocationReason;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\ListAdminSessionsResponder;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\RevokeAdminSessionResponder;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\PermissionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AdminSessionFixture;

final class AdminSessionHttpTest extends TestCase
{
    private AdminSessionFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new AdminSessionFixture(self::createStub(...));
        $this->fixture->grant(
            $this->fixture->managedPermission('READ_SESSIONS'),
            $this->fixture->managedPermission('DELETE_SESSIONS')
        );
        $actor = $this->fixture->user('actor', admin: true);
        $this->fixture->authenticate($actor, $this->fixture->session($actor));
    }

    #[TestWith(['', 1, 25])]
    #[TestWith(['?per_page=100&page=1000', 1000, 100])]
    public function test_pagination_defaults_to_the_contract_and_accepts_its_upper_limits(string $query, int $page, int $size): void
    {
        $input = AdminSessionInput::pagination(Request::create('/'.$query));

        self::assertSame([$page, $size], [$input->page(), $input->perPage()]);
    }

    #[TestWith(['?page=1&p%61ge=2'])]
    #[TestWith(['?page[]=1'])]
    #[TestWith(['?page=0'])]
    #[TestWith(['?per_page=101'])]
    public function test_invalid_pagination_does_not_use_php_query_collapsing(string $query): void
    {
        $this->expectException(InvalidInput::class);
        AdminSessionInput::pagination(Request::create('/'.$query));
    }

    #[TestWith(['user'])]
    #[TestWith(['session'])]
    public function test_invalid_ids_are_transport_failures(string $method): void
    {
        $this->expectException(InvalidInput::class);
        AdminSessionInput::$method('invalid');
    }

    public function test_http_dispatch_requires_active_admission_even_after_a_successful_middleware_chain(): void
    {
        $userId = $this->fixture->user('target')->getId()->toString();
        [$request, $admission] = $this->serving($userId);
        $admission->handle($request, static fn (): Response => new Response());

        $this->expectExceptionMessage('The route has no matching active session admission.');
        $this->listAction($admission)->handle($request, $userId);
    }

    public function test_list_uses_the_admitted_snapshot_and_explicit_safe_mapping(): void
    {
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $userId = $target->getId()->toString();
        [$request, $admission] = $this->serving($userId);
        $action = $this->listAction($admission);
        $response = $admission->handle($request, function (Request $request) use ($action, $userId): Response {
            $this->fixture->identity = null;

            return $action->handle($request, $userId);
        });
        $data = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];

        self::assertSame(1, $data['total_records']);
        self::assertSame([
            'session_id'          => $session->getId()->toString(),
            'browser_family'      => 'Unknown',
            'device_class'        => 'unknown',
            'created_at'          => '2026-10-24T12:00:00+00:00',
            'last_activity_at'    => '2026-10-24T12:00:00+00:00',
            'idle_expires_at'     => '2026-10-24T13:00:00+00:00',
            'absolute_expires_at' => '2026-10-25T12:00:00+00:00',
            'remembered'          => false,
            'current'             => false
        ], $data['records'][0]);
    }

    public function test_a_different_serving_operation_cannot_use_the_active_admission(): void
    {
        $target = $this->fixture->user('target');
        $userId = $target->getId()->toString();
        $sessionId = $this->fixture->session($target)->getId()->toString();
        [$request, $admission] = $this->serving($userId, $sessionId);
        $action = $this->listAction($admission);

        $this->expectExceptionMessage('The route has no matching active session admission.');
        $admission->handle($request, static fn (Request $request): Response => $action->handle($request, $userId));
    }

    public function test_revoke_request_admission_must_match_the_selected_session(): void
    {
        $target = $this->fixture->user('target')->getId();
        [$request, $admission] = $this->serving($target->toString(), RefreshSessionId::generate()->toString());

        $this->expectExceptionMessage('The route has no matching active session admission.');
        $admission->handle($request, static function (Request $request) use ($admission, $target): Response {
            $admission->takeRevocation($request, $target, RefreshSessionId::generate());

            return new Response();
        });
    }

    public function test_shared_target_policy_requires_the_admitted_permission_for_that_operation(): void
    {
        $this->fixture->grant($this->fixture->managedPermission('READ_SESSIONS'));
        $declaration = AdminSessionAdmission::declarationFor(ListActiveSessions::class);
        $snapshot = new PermissionAdmission()->admit($declaration, $this->fixture->admission->authority());
        $target = $this->fixture->user('target')->getId();

        $this->expectExceptionMessage('A matching admitted User operation is required.');
        $this->fixture->admission->admitTarget(RevokeSession::class, $target, $snapshot);
    }

    public function test_revoke_uses_the_trimmed_reason_checked_before_handle_and_returns_no_audit_data(): void
    {
        $target = $this->fixture->user('target');
        $userId = $target->getId()->toString();
        $sessionId = $this->fixture->session($target)->getId()->toString();
        [$request, $admission] = $this->serving($userId, $sessionId, '{"reason":"  End old session  "}');
        $action = $this->revokeAction($request, $admission);

        $response = $admission->handle($request, static fn (Request $request): Response => new ValidateRevocationReason()->handle(
            $request,
            static function (Request $request) use ($action, $userId, $sessionId): Response {
                self::assertSame('End old session', $request->attributes->get(SessionRevocationReason::class)->toString());

                return $action->handle($request, $userId, $sessionId);
            }
        ));

        self::assertSame('{"status":"success","data":null}', $response->getContent());
        self::assertSame(1, $this->fixture->writes);
        self::assertFalse($request->attributes->has(SessionRevocationReason::class));
    }

    public function test_rejected_session_target_becomes_a_generic_conflict(): void
    {
        $userId = $this->fixture->user('target')->getId()->toString();
        $sessionId = RefreshSessionId::generate()->toString();
        [$request, $admission] = $this->serving($userId, $sessionId, '{"reason":"End old session"}');
        $action = $this->revokeAction($request, $admission);

        $this->expectException(StateConflict::class);
        $admission->handle($request, static fn (Request $request): Response => new ValidateRevocationReason()->handle(
            $request,
            static fn (Request $request): Response => $action->handle($request, $userId, $sessionId)
        ));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_missing_user_or_unusable_session_becomes_a_generic_conflict(bool $missingUser): void
    {
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $sessionId = $session->getId()->toString();
        $this->fixture->sessions[$sessionId] = $session->revoke();
        $userId = ($missingUser ? UserId::generate() : $target->getId())->toString();
        [$request, $admission] = $this->serving($userId, $sessionId, '{"reason":"End old session"}');
        $action = $this->revokeAction($request, $admission);

        $this->expectException(StateConflict::class);
        $admission->handle($request, static fn (Request $request): Response => new ValidateRevocationReason()->handle(
            $request,
            static fn (Request $request): Response => $action->handle($request, $userId, $sessionId)
        ));
    }

    public function test_revoke_without_validated_input_stops_before_dispatch(): void
    {
        [$request, $admission] = $this->serving('unused');
        $this->expectException(LogicException::class);
        $this->revokeAction($request, $admission)->handle($request, '', '');
    }

    #[TestWith(['{"reason":"first","reason":"second"}'])]
    #[TestWith(['{"reason":"reason\\u0000invalid"}'])]
    #[TestWith(['{"reason":""}'])]
    #[TestWith(['{"reason":"  "}'])]
    #[TestWith(['{"reason":"contains https://example.test"}'])]
    #[TestWith(['{"reason":"includes a password"}'])]
    #[TestWith(['{"reason":"\\x"}'])]
    #[TestWith(['{"different":"text"}'])]
    #[TestWith(['{"reason":"valid"}', 'text/plain'])]
    public function test_invalid_reason_stops_before_the_action(string $body, string $type = 'application/json'): void
    {
        $request = Request::create('/', 'DELETE', server: ['CONTENT_TYPE' => $type], content: $body);
        $this->expectException(InvalidInput::class);
        new ValidateRevocationReason()->handle($request, static fn () => self::fail('Invalid reason reached the Action.'));
    }

    public function test_reason_limit_counts_unicode_characters_and_rejects_longer_text(): void
    {
        $content = str_repeat('雪', 500);
        $headers = ['CONTENT_TYPE' => 'application/json'];
        $valid = Request::create('/', 'DELETE', server: $headers, content: json_encode(['reason' => $content], JSON_THROW_ON_ERROR));
        $validator = new ValidateRevocationReason();
        $validator->handle($valid, static function (Request $request) use ($content): Response {
            self::assertSame($content, $request->attributes->get(SessionRevocationReason::class)->toString());

            return new Response();
        });

        $invalid = Request::create('/', 'DELETE', server: $headers, content: json_encode(['reason' => $content.'雪'], JSON_THROW_ON_ERROR));
        $this->expectException(InvalidInput::class);
        $validator->handle($invalid, static fn () => self::fail('The oversized reason was accepted.'));
    }

    /** @return array{Request, AdminSessionRequestAdmission} */
    private function serving(string $userId, ?string $sessionId = null, ?string $body = null): array
    {
        $path = '/users/'.$userId.'/sessions';
        $request = Request::create(
            $sessionId === null ? $path : $path.'/'.$sessionId,
            $sessionId === null ? 'GET' : 'DELETE',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $body
        );
        $list = new Route(['GET'], '/users/{userId}/sessions', ['uses' => ListAdminSessionsAction::class.'@handle']);
        $revoke = new Route(['DELETE'], '/users/{userId}/sessions/{sessionId}', ['uses' => RevokeAdminSessionAction::class.'@handle']);
        $route = ($sessionId === null ? $list : $revoke)->bind($request);
        $request->setRouteResolver(static fn (): Route => $route);
        $router = self::createStub(Router::class);
        $router->method('getCurrentRoute')->willReturn($route);

        return [$request, new AdminSessionRequestAdmission($router, $list, $revoke, $this->fixture->admission->authority(...))];
    }

    private function listAction(AdminSessionRequestAdmission $requests): ListAdminSessionsAction
    {
        $entry = $this->fixture->entry(self::createStub(TransactionalUnitOfWork::class), self::createStub(EventDispatcher::class));

        return new ListAdminSessionsAction($requests, $this->fixture->admission, $entry->admitted, $entry->queries, new ListAdminSessionsResponder());
    }

    private function revokeAction(Request $request, AdminSessionRequestAdmission $requests): RevokeAdminSessionAction
    {
        $transaction = self::createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $work): mixed => $work());
        $entry = $this->fixture->entry($transaction, self::createStub(EventDispatcher::class));

        $this->fixture->requestAdmission = static fn (UserId $target, RefreshSessionId $session): SecurityContext => $requests->takeRevocation($request, $target, $session);

        return new RevokeAdminSessionAction($this->fixture->admission, $entry->commands, new RevokeAdminSessionResponder());
    }
}
