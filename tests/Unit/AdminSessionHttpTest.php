<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Users\Sessions\ListAdminSessionsAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\RevokeAdminSessionAction;
use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\ListAdminSessionsResponder;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\RevokeAdminSessionResponder;
use Closure;
use Fight\AccessControl\Adapter\Middleware\Laravel\PermissionMiddleware;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Repository\ResultSet;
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

    #[TestWith(['mistyped-user', '90de0733-8566-4fb6-8fd9-ac39d6cb1f4a'])]
    #[TestWith(['90de0733-8566-4fb6-8fd9-ac39d6cb1f4a', 'mistyped-session'])]
    public function test_revoke_rejects_each_mistyped_route_id_before_dispatch(string $userId, string $sessionId): void
    {
        [$request, $permission] = $this->serving($userId, $sessionId, '{"reason":"Retired device"}');

        $this->expectException(InvalidInput::class);
        $this->dispatch($request, $permission, 'json-field', $this->revokeAction()->handle(...));
    }

    public function test_list_without_validated_input_stops_before_dispatch(): void
    {
        $this->expectException(LogicException::class);
        $this->listAction()->handle(Request::create('/'));
    }

    public function test_revoke_without_validated_input_stops_before_dispatch(): void
    {
        [$request] = $this->serving('unused', 'session');
        $this->expectException(LogicException::class);
        $this->revokeAction()->handle($request);
    }

    public function test_list_dispatches_the_admitted_identity_and_exact_validated_input(): void
    {
        $actor = $this->fixture->identity;
        $target = $this->fixture->user('target')->getId();
        [$request, $permission] = $this->serving($target->toString(), query: '?page=2&per_page=5');
        $bus = self::createMock(QueryBus::class);
        $bus->expects(self::once())->method('fetch')->with(self::callback(static function (ListActiveSessions $query) use ($actor, $target): bool {
            self::assertSame($actor->getUserId(), $query->getActorId());
            self::assertSame($actor->getRefreshSessionId(), $query->getCurrentSessionId());
            self::assertTrue($target->equals($query->getUserId()));
            self::assertSame([2, 5], [$query->getPagination()->page(), $query->getPagination()->perPage()]);

            return true;
        }))->willReturn(ResultSet::strict(2, 5, 0, ArrayList::of(SessionView::class)));

        $this->dispatch($request, $permission, 'query', $this->listAction($bus)->handle(...));

        self::assertFalse($request->attributes->has(SecurityContext::class));
    }

    public function test_list_uses_the_admitted_snapshot_and_explicit_safe_mapping(): void
    {
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        [$request, $permission] = $this->serving($target->getId()->toString());
        $action = $this->listAction();
        $response = $this->dispatch($request, $permission, 'query', function (Request $request) use ($action): Response {
            $this->fixture->identity = null;

            return $action->handle($request);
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
        $session = $this->fixture->session($target);
        [$request, $permission] = $this->serving($target->getId()->toString(), $session->getId()->toString(), '{"reason":"Retired device"}');

        $this->expectException(LogicException::class);
        $this->dispatch($request, $permission, 'json-field', $this->listAction()->handle(...));
    }

    public function test_revoke_request_admission_must_match_the_selected_session(): void
    {
        $target = $this->fixture->user('target');
        [$request, $permission] = $this->serving($target->getId()->toString(), RefreshSessionId::generate()->toString(), '{"reason":"Retired device"}');
        $action = $this->revokeAction();

        $this->expectException(LogicException::class);
        $this->dispatch($request, $permission, 'json-field', function (Request $request) use ($action, $target): Response {
            $request->route()->setParameter('sessionId', $this->fixture->session($target)->getId()->toString());

            return $action->handle($request);
        });
    }

    public function test_revoke_dispatches_the_exact_session_with_a_trimmed_reason_and_returns_no_audit_data(): void
    {
        $actor = $this->fixture->identity;
        $target = $this->fixture->user('target');
        $sessionId = $this->fixture->session($target)->getId();
        [$request, $permission] = $this->serving($target->getId()->toString(), $sessionId->toString(), '{"reason":"  End old session  "}');
        $bus = self::createMock(CommandBus::class);
        $bus->expects(self::once())->method('execute')->with(self::callback(static function (RevokeSession $command) use ($actor, $sessionId): bool {
            self::assertSame($actor->getUserId(), $command->getActorId());
            self::assertSame($actor->getRefreshSessionId(), $command->getCurrentSessionId());
            self::assertTrue($sessionId->equals($command->getTargetSessionId()));
            self::assertSame('End old session', $command->getReason()?->toString());

            return true;
        }));

        $response = $this->dispatch($request, $permission, 'json-field', $this->revokeAction($bus)->handle(...));

        self::assertSame('{"status":"success","data":null}', $response->getContent());
        self::assertFalse($request->attributes->has(ApplicationData::class));
    }

    public function test_rejected_session_target_becomes_a_generic_conflict(): void
    {
        $userId = $this->fixture->user('target')->getId()->toString();
        $sessionId = RefreshSessionId::generate()->toString();
        [$request, $permission] = $this->serving($userId, $sessionId, '{"reason":"End old session"}');
        $this->expectException(StateConflict::class);
        $this->dispatch($request, $permission, 'json-field', $this->revokeAction()->handle(...));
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
        [$request, $permission] = $this->serving($userId, $sessionId, '{"reason":"End old session"}');
        $this->expectException(StateConflict::class);
        $this->dispatch($request, $permission, 'json-field', $this->revokeAction()->handle(...));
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
    public function test_invalid_reason_does_not_dispatch(string $body, string $type = 'application/json', string $query = ''): void
    {
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        [$request, $permission] = $this->serving($target->getId()->toString(), $session->getId()->toString(), $body, $query);
        $request->headers->set('Content-Type', $type);
        $bus = self::createMock(CommandBus::class);
        $bus->expects(self::never())->method('execute');

        $this->expectException(InvalidInput::class);
        $this->dispatch($request, $permission, 'json-field', $this->revokeAction($bus)->handle(...));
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

    /** @return array{Request, PermissionMiddleware} */
    private function serving(string $userId, ?string $sessionId = null, ?string $body = null, string $query = ''): array
    {
        $path = '/users/'.$userId.'/sessions';
        $request = Request::create(
            ($sessionId === null ? $path : $path.'/'.$sessionId).$query,
            $sessionId === null ? 'GET' : 'DELETE',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $body
        );
        $action = ($sessionId === null ? ListAdminSessionsAction::class : RevokeAdminSessionAction::class).'@handle';
        $route = new Route(
            [$request->getMethod()],
            '/users/{userId}/sessions'.($sessionId === null ? '' : '/{sessionId}'),
            ['uses' => $action, 'controller' => $action]
        )->bind($request);
        $request->setRouteResolver(static fn (): Route => $route);
        $router = self::createStub(Router::class);
        $router->method('getCurrentRoute')->willReturn($route);

        return [$request, new PermissionMiddleware($router, [[$route, null]], $this->fixture->admission->authority(...))];
    }

    private function listAction(?QueryBus $bus = null): ListAdminSessionsAction
    {
        $entry = $this->fixture->entry(self::createStub(TransactionalUnitOfWork::class), self::createStub(EventDispatcher::class));

        return new ListAdminSessionsAction($bus ?? $entry->queries, new ListAdminSessionsResponder(), $this->fixture->admission, $this->fixture->listAuthorization);
    }

    private function revokeAction(?CommandBus $bus = null): RevokeAdminSessionAction
    {
        $transaction = self::createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $work): mixed => $work());
        $entry = $this->fixture->entry($transaction, self::createStub(EventDispatcher::class));

        return new RevokeAdminSessionAction($bus ?? $entry->commands, new RevokeAdminSessionResponder(), $this->fixture->admission, $this->fixture->revokeAuthorization);
    }

    /** @param Closure(Request): Response $action */
    private function dispatch(Request $request, PermissionMiddleware $permission, string $source, Closure $action): Response
    {
        return $permission->handle($request, static fn (Request $request): Response => new ValidateInput()->handle($request, $action, $source));
    }
}
