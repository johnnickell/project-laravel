<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Users\Sessions\ListAdminSessionsAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\RevokeAdminSessionAction;
use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\ValidateAdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\ListAdminSessionsResponder;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\RevokeAdminSessionResponder;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Closure;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\PermissionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Application\Validation\Data\ApplicationData;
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
    #[TestWith(['?per_p%61ge=100&page=%31%30%30%30', 1000, 100])]
    public function test_pagination_defaults_to_the_contract_and_accepts_its_upper_limits(string $query, int $page, int $size): void
    {
        [$request] = $this->serving('user', query: $query);
        new ValidateInput()->handle($request, static function (Request $request) use ($page, $size): Response {
            $input = AdminSessionInput::pagination($request->attributes->get(ApplicationData::class));
            self::assertSame([$page, $size], [$input->page(), $input->perPage()]);

            return new Response();
        }, 'query');
        self::assertFalse($request->attributes->has(ApplicationData::class));
    }

    #[TestWith(['?page=1&p%61ge=2'])]
    #[TestWith(['?page[]=1'])]
    #[TestWith(['?page=0'])]
    #[TestWith(['?page=01'])]
    #[TestWith(['?per_page=101'])]
    public function test_invalid_pagination_does_not_use_php_query_collapsing(string $query): void
    {
        [$request] = $this->serving('user', query: $query);
        $this->expectException(InvalidInput::class);
        new ValidateInput()->handle($request, static fn () => self::fail('Invalid pagination was accepted.'), 'query');
    }

    public function test_validation_passes_through_without_a_declaration(): void
    {
        $request = Request::create('/');
        $response = new Response();
        self::assertSame($response, new ValidateInput()->handle($request, static fn (): Response => $response, 'query'));
        self::assertFalse($request->attributes->has(ApplicationData::class));
    }

    public function test_unknown_declared_input_source_stops_before_the_action(): void
    {
        [$request] = $this->serving('user');
        $this->expectExceptionMessage('Unknown validation input source.');
        new ValidateInput()->handle($request, static fn () => self::fail('Invalid wiring reached the Action.'), 'unknown');
    }

    #[TestWith(['user'])]
    #[TestWith(['session'])]
    public function test_invalid_ids_are_transport_failures(string $method): void
    {
        $this->expectException(InvalidInput::class);
        AdminSessionInput::$method('invalid');
    }

    #[TestWith(['mistyped-user', '90de0733-8566-4fb6-8fd9-ac39d6cb1f4a'])]
    #[TestWith(['90de0733-8566-4fb6-8fd9-ac39d6cb1f4a', 'mistyped-session'])]
    public function test_revoke_rejects_each_mistyped_route_id_before_dispatch(string $userId, string $sessionId): void
    {
        [$request, $admission] = $this->serving($userId, $sessionId);
        $request->attributes->set(ApplicationData::class, new ApplicationData(['reason' => 'Retired device']));

        $this->expectException(InvalidInput::class);
        $this->input($admission)->handle($request, static fn () => self::fail('A malformed route ID reached the Action.'), 'revoke');
    }

    public function test_http_dispatch_requires_active_admission_even_after_a_successful_middleware_chain(): void
    {
        $userId = $this->fixture->user('target')->getId()->toString();
        [$request, $admission] = $this->serving($userId);
        $admission->handle($request, static fn (): Response => new Response());

        $this->expectExceptionMessage('The route has no matching active session admission.');
        $this->list($admission, $request, static fn () => self::fail('Admission escaped the request.'));
    }

    public function test_list_without_validated_input_stops_before_dispatch(): void
    {
        $this->expectExceptionMessage('The route has no validated session list input.');
        $this->listAction()->handle(Request::create('/'));
    }

    #[TestWith([null, 'list', 'A user route parameter is required.'])]
    #[TestWith(['user', 'list', 'The route has no validated admin session input.', false])]
    #[TestWith(['user', 'unknown', 'Unknown admin session input declaration.'])]
    #[TestWith(['user', 'revoke', 'The route has no validated revocation input.'])]
    public function test_miswired_validation_cannot_reach_the_action(?string $user, string $operation, string $error, bool $validated = true): void
    {
        [, $admission] = $this->serving('user');
        $request = Request::create('/');
        $route = new Route(['GET'], '/{userId?}', []);
        $route->bind($request);
        if ($user !== null) {
            $route->setParameter('userId', $user);
        }
        $request->setRouteResolver(static fn (): Route => $route);

        if ($validated) {
            $request->attributes->set(ApplicationData::class, new ApplicationData([]));
        }
        $this->expectExceptionMessage($error);
        $this->input($admission)->handle($request, static fn () => self::fail('Invalid wiring reached the Action.'), $operation);
    }

    public function test_request_scope_consumes_the_admitted_identity_without_exposing_it_as_an_attribute(): void
    {
        $actor = $this->fixture->identity->getUserId();
        $userId = $this->fixture->user('target')->getId()->toString();
        [$request, $admission] = $this->serving($userId);
        $response = new Response();

        $result = $admission->handle(
            $request,
            function (Request $request) use ($admission, $userId, $actor, $response): Response {
                self::assertFalse($request->attributes->has(SecurityContext::class));
                $principal = $admission->take($request, ListActiveSessions::class, $userId)
                    ->getAuthenticatedAuthority();
                self::assertInstanceOf(AuthenticatedUserPrincipal::class, $principal);
                self::assertSame($actor, $principal->getUserId());
                try {
                    $admission->take($request, ListActiveSessions::class, $userId);
                    self::fail('Request admission was not consumed.');
                } catch (LogicException $refusal) {
                    self::assertSame('The route has no matching active session admission.', $refusal->getMessage());
                }

                return $response;
            }
        );

        self::assertSame($response, $result);
    }

    public function test_unconsumed_admission_does_not_escape_its_request_scope(): void
    {
        $userId = $this->fixture->user('target')->getId()->toString();
        [$request, $admission] = $this->serving($userId);
        $admission->handle($request, static fn (): Response => new Response());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The route has no matching active session admission.');
        $admission->take($request, ListActiveSessions::class, $userId);
    }

    public function test_typed_list_input_is_available_only_during_the_admitted_continuation(): void
    {
        $actor = $this->fixture->identity;
        $target = $this->fixture->user('target')->getId();
        [$request, $admission] = $this->serving($target->toString());
        $request->attributes->set(ApplicationData::class, new ApplicationData(['page' => '2', 'per_page' => '5']));
        $input = $this->input($admission);
        $response = new Response();

        $result = $admission->handle($request, fn (Request $request): Response => $input->handle(
            $request,
            function (Request $request) use ($actor, $target, $response): Response {
                $query = $request->attributes->get(ListActiveSessions::class);
                self::assertInstanceOf(ListActiveSessions::class, $query);
                self::assertSame($actor->getUserId(), $query->getActorId());
                self::assertSame($actor->getRefreshSessionId(), $query->getCurrentSessionId());
                self::assertTrue($target->equals($query->getUserId()));
                self::assertSame([2, 5], [$query->getPagination()->page(), $query->getPagination()->perPage()]);
                $this->fixture->admitted->assertAllowed(ListActiveSessions::class, $query->getActorId());

                return $response;
            },
            'list'
        ));

        self::assertSame($response, $result);
        self::assertFalse($request->attributes->has(ListActiveSessions::class));
    }

    public function test_typed_revocation_binds_the_session_and_reason_without_dispatching(): void
    {
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target)->getId();
        [$request, $admission] = $this->serving($target->getId()->toString(), $session->toString());
        $request->attributes->set(ApplicationData::class, new ApplicationData(['reason' => '  Device retired  ']));
        $input = $this->input($admission);

        $admission->handle($request, fn (Request $request): Response => $input->handle(
            $request,
            function (Request $request) use ($session): Response {
                $command = $request->attributes->get(RevokeSession::class);
                self::assertInstanceOf(RevokeSession::class, $command);
                self::assertTrue($session->equals($command->getTargetSessionId()));
                self::assertSame('Device retired', $command->getReason()?->toString());
                $this->fixture->admitted->assertAllowed(RevokeSession::class, $command->getActorId());

                return new Response();
            },
            'revoke'
        ));

        self::assertFalse($request->attributes->has(RevokeSession::class));
        self::assertSame(0, $this->fixture->writes);
    }

    public function test_missing_revocation_target_is_translated_before_entering_the_continuation(): void
    {
        [$request, $admission] = $this->serving(
            UserId::generate()->toString(),
            RefreshSessionId::generate()->toString()
        );
        $request->attributes->set(ApplicationData::class, new ApplicationData(['reason' => 'Device retired']));
        $input = $this->input($admission);

        $this->expectException(StateConflict::class);
        $admission->handle($request, fn (Request $request): Response => $input->handle(
            $request,
            static fn () => self::fail('An unavailable target reached the continuation.'),
            'revoke'
        ));
    }

    public function test_list_uses_the_admitted_snapshot_and_explicit_safe_mapping(): void
    {
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $userId = $target->getId()->toString();
        [$request, $admission] = $this->serving($userId);
        $action = $this->listAction();
        $response = $admission->handle($request, function (Request $request) use ($admission, $action): Response {
            $this->fixture->identity = null;

            return $this->list($admission, $request, $action->handle(...));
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
        $this->expectExceptionMessage('The route has no matching active session admission.');
        $request->attributes->set(ApplicationData::class, new ApplicationData([]));
        $admission->handle($request, fn (Request $request): Response => $this->input($admission)->handle($request, $this->listAction()->handle(...), 'list'));
    }

    public function test_revoke_request_admission_must_match_the_selected_session(): void
    {
        $target = $this->fixture->user('target')->getId();
        [$request, $admission] = $this->serving($target->toString(), RefreshSessionId::generate()->toString());

        $this->expectExceptionMessage('The route has no matching active session admission.');
        $admission->handle($request, static function (Request $request) use ($admission, $target): Response {
            $admission->take($request, RevokeSession::class, $target->toString(), RefreshSessionId::generate()->toString());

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
        $action = $this->revokeAction();

        $response = $this->revoke($admission, $request, static function (Request $request) use ($action): Response {
            self::assertSame('End old session', $request->attributes->get(RevokeSession::class)->getReason()?->toString());

            return $action->handle($request);
        });

        self::assertSame('{"status":"success","data":null}', $response->getContent());
        self::assertSame(1, $this->fixture->writes);
        self::assertFalse($request->attributes->has(ApplicationData::class));
    }

    public function test_rejected_session_target_becomes_a_generic_conflict(): void
    {
        $userId = $this->fixture->user('target')->getId()->toString();
        $sessionId = RefreshSessionId::generate()->toString();
        [$request, $admission] = $this->serving($userId, $sessionId, '{"reason":"End old session"}');
        $this->expectException(StateConflict::class);
        $this->revoke($admission, $request, $this->revokeAction()->handle(...));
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
        $this->expectException(StateConflict::class);
        $this->revoke($admission, $request, $this->revokeAction()->handle(...));
    }

    public function test_revoke_without_validated_input_stops_before_dispatch(): void
    {
        [$request] = $this->serving('unused');
        $this->expectException(LogicException::class);
        $this->revokeAction()->handle($request);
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
    #[TestWith(['{"reason":"valid"}', 'application/json', '?page=1'])]
    public function test_invalid_reason_stops_before_the_action(string $body, string $type = 'application/json', string $query = ''): void
    {
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        [$request, $admission] = $this->serving($target->getId()->toString(), $session->getId()->toString(), $body, $query);
        $request->headers->set('Content-Type', $type);
        $this->expectException(InvalidInput::class);
        $this->revoke($admission, $request, static fn () => self::fail('Invalid reason reached the Action.'));
    }

    public function test_reason_limit_counts_unicode_characters_and_rejects_longer_text(): void
    {
        $content = str_repeat('雪', 500);
        [$valid] = $this->serving('user', 'session', json_encode(['reason' => $content], JSON_THROW_ON_ERROR));
        $validator = new ValidateInput();
        $validator->handle($valid, static function (Request $request) use ($content): Response {
            self::assertSame($content, $request->attributes->get(ApplicationData::class)->get('reason'));

            return new Response();
        }, 'json-field');

        [$invalid] = $this->serving('user', 'session', json_encode(['reason' => $content.'雪'], JSON_THROW_ON_ERROR));
        $this->expectException(InvalidInput::class);
        $validator->handle($invalid, static fn () => self::fail('The oversized reason was accepted.'), 'json-field');
    }

    /** @return array{Request, AdminSessionRequestAdmission} */
    private function serving(string $userId, ?string $sessionId = null, ?string $body = null, string $query = ''): array
    {
        $path = '/users/'.$userId.'/sessions';
        $request = Request::create(
            ($sessionId === null ? $path : $path.'/'.$sessionId).$query,
            $sessionId === null ? 'GET' : 'DELETE',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $body
        );
        $listAction = ListAdminSessionsAction::class.'@handle';
        $revokeAction = RevokeAdminSessionAction::class.'@handle';
        $list = new Route(['GET'], '/users/{userId}/sessions', ['uses' => $listAction, 'controller' => $listAction]);
        $revoke = new Route(['DELETE'], '/users/{userId}/sessions/{sessionId}', ['uses' => $revokeAction, 'controller' => $revokeAction]);
        $route = ($sessionId === null ? $list : $revoke)->bind($request);
        $request->setRouteResolver(static fn (): Route => $route);
        $router = self::createStub(Router::class);
        $router->method('getCurrentRoute')->willReturn($route);

        return [$request, new AdminSessionRequestAdmission($router, $list, $revoke, $this->fixture->admission->authority(...))];
    }

    private function listAction(): ListAdminSessionsAction
    {
        $entry = $this->fixture->entry(self::createStub(TransactionalUnitOfWork::class), self::createStub(EventDispatcher::class));

        return new ListAdminSessionsAction($entry->queries, new ListAdminSessionsResponder());
    }

    private function revokeAction(): RevokeAdminSessionAction
    {
        $transaction = self::createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $work): mixed => $work());
        $entry = $this->fixture->entry($transaction, self::createStub(EventDispatcher::class));

        return new RevokeAdminSessionAction($entry->commands, new RevokeAdminSessionResponder());
    }

    private function input(AdminSessionRequestAdmission $requests): ValidateAdminSessionInput
    {
        return new ValidateAdminSessionInput($requests, $this->fixture->admission, $this->fixture->admitted);
    }

    /** @param Closure(Request): Response $next */
    private function list(AdminSessionRequestAdmission $admission, Request $request, Closure $next): Response
    {
        return new ValidateInput()->handle(
            $request,
            fn (Request $request): Response => $this->input($admission)->handle($request, $next, 'list'),
            'query'
        );
    }

    /** @param Closure(Request): Response $next */
    private function revoke(AdminSessionRequestAdmission $admission, Request $request, Closure $next): Response
    {
        return $admission->handle($request, fn (Request $request): Response => new ValidateInput()->handle(
            $request,
            fn (Request $request): Response => $this->input($admission)->handle($request, $next, 'revoke'),
            'json-field'
        ));
    }
}
