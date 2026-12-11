<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\AccessControl\AdminSessions;
use App\Adapter\AccessControl\Http\AdminSessionInput;
use App\Adapter\AccessControl\Http\ListAdminSessionsAction;
use App\Adapter\AccessControl\Http\ListAdminSessionsResponder;
use App\Adapter\AccessControl\Http\RevokeAdminSessionAction;
use App\Adapter\AccessControl\Http\RevokeAdminSessionResponder;
use App\Adapter\AccessControl\Http\ValidateRevocationReason;
use App\Application\AccessControl\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Admission\PermissionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Illuminate\Http\Request;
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

    public function test_no_authority_context_cannot_invoke_the_admitted_path(): void
    {
        $this->expectException(LogicException::class);
        AdminSessionInput::admitted(Request::create('/'));
    }

    public function test_list_uses_the_admitted_snapshot_and_explicit_safe_mapping(): void
    {
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $request = $this->admitted(ListActiveSessions::class);
        $action = new ListAdminSessionsAction($this->entry(), new ListAdminSessionsResponder());
        $this->fixture->identity = null;

        $data = $action->handle($request, $target->getId()->toString())->getData(true)['data'];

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

    public function test_permission_snapshot_for_read_is_not_a_revocation_grant(): void
    {
        $this->fixture->grant($this->fixture->managedPermission('READ_SESSIONS'));
        $request = $this->admitted(ListActiveSessions::class);
        $context = AdminSessionInput::admitted($request);
        $target = $this->fixture->user('target');
        $this->expectException(LogicException::class);
        $this->fixture->admission->admitTarget(RevokeSession::class, $target->getId(), $context);
    }

    public function test_revoke_uses_the_trimmed_reason_checked_before_handle_and_returns_no_audit_data(): void
    {
        $target = $this->fixture->user('target');
        $session = $this->fixture->session($target);
        $request = $this->admitted(RevokeSession::class, '{"reason":"  End old session  "}');
        $action = new RevokeAdminSessionAction($this->entry(), new RevokeAdminSessionResponder());

        $response = new ValidateRevocationReason()->handle($request, function (Request $request) use ($action, $target, $session): Response {
            self::assertSame('End old session', $request->attributes->get(SessionRevocationReason::class)->toString());

            return $action->handle($request, $target->getId()->toString(), $session->getId()->toString());
        });

        self::assertSame('{"status":"success","data":null}', $response->getContent());
        self::assertSame(1, $this->fixture->writes);
        self::assertFalse($request->attributes->has(SessionRevocationReason::class));
    }

    public function test_rejected_session_target_becomes_a_generic_conflict(): void
    {
        $target = $this->fixture->user('target');
        $request = $this->admitted(RevokeSession::class, '{"reason":"End old session"}');
        $action = new RevokeAdminSessionAction($this->entry(), new RevokeAdminSessionResponder());

        $this->expectException(StateConflict::class);
        new ValidateRevocationReason()->handle($request, fn (Request $request): Response => $action->handle(
            $request,
            $target->getId()->toString(),
            RefreshSessionId::generate()->toString()
        ));
    }

    public function test_revoke_without_validated_input_stops_before_dispatch(): void
    {
        $this->expectException(LogicException::class);
        new RevokeAdminSessionAction($this->entry(), new RevokeAdminSessionResponder())->handle(Request::create('/'), '', '');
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

    private function admitted(string $operation, ?string $body = null): Request
    {
        $request = Request::create('/', $body === null ? 'GET' : 'DELETE', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
        $declaration = AdminSessionAdmission::declarationFor($operation);
        $context = new PermissionAdmission()->admit($declaration, $this->fixture->admission->authority());
        $request->attributes->set(SecurityContext::class, $context);

        return $request;
    }

    private function entry(): AdminSessions
    {
        $transaction = self::createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $work): mixed => $work());

        return $this->fixture->entry($transaction, self::createStub(EventDispatcher::class));
    }
}
