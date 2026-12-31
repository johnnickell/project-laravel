<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Me\CurrentPrincipalAction;
use App\Adapter\Http\Responder\Api\V1\Me\CurrentPrincipalResponder;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalRole;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CurrentPrincipalActionTest extends TestCase
{
    public function test_current_principal_looks_up_the_admitted_user_and_publishes_only_the_safe_identity(): void
    {
        $id = UserId::generate();
        $queries = self::createMock(QueryBus::class);
        $queries->expects(self::once())->method('fetch')->with(self::callback(
            static fn (GetUserById $query): bool => $query->getUserId()->equals($id)
        ))->willReturn(self::view($id, UserState::ACTIVE));

        $response = new CurrentPrincipalAction($queries, new CurrentPrincipalResponder())->handle(self::admitted($id));

        self::assertSame(['status' => 'success', 'data' => [
            'user_id'     => $id->toString(),
            'email'       => 'member@example.test',
            'roles'       => ['ROLE_ALPHA', 'ROLE_ZULU'],
            'permissions' => ['ALPHA', 'ZULU']
        ]], $response->getData(true));
    }

    public function test_absent_admission_does_not_read_a_user(): void
    {
        $queries = self::createMock(QueryBus::class);
        $queries->expects(self::never())->method('fetch');

        $this->expectException(AuthenticationRequired::class);
        new CurrentPrincipalAction($queries, new CurrentPrincipalResponder())->handle(Request::create('/'));
    }

    #[TestWith(['missing'])]
    #[TestWith(['pending'])]
    #[TestWith(['wrong identity'])]
    public function test_unavailable_identity_is_reported_as_unauthenticated(string $outcome): void
    {
        $id = UserId::generate();
        $queries = self::createStub(QueryBus::class);
        $queries->method('fetch')->willReturnCallback(static fn (): UserView => match ($outcome) {
            'missing' => throw new ResourceNotFound(),
            'pending' => self::view($id, UserState::PENDING_ACTIVATION),
            default   => self::view(UserId::generate(), UserState::ACTIVE),
        });

        $this->expectException(AuthenticationRequired::class);
        new CurrentPrincipalAction($queries, new CurrentPrincipalResponder())->handle(self::admitted($id));
    }

    private static function admitted(UserId $id): Request
    {
        $principal = new AuthenticatedUserPrincipal($id, RefreshSessionId::generate(), 1, [
            new PrincipalRole(RoleId::generate(), RoleName::fromString('ROLE_ZULU')),
            new PrincipalRole(RoleId::generate(), RoleName::fromString('ROLE_ALPHA'))
        ], [
            new PrincipalPermission(PermissionId::generate(), PermissionName::fromString('ZULU')),
            new PrincipalPermission(PermissionId::generate(), PermissionName::fromString('ALPHA'))
        ]);
        $request = Request::create('/');
        $request->attributes->set(SecurityContext::class, new SecurityContext($principal));

        return $request;
    }

    private static function view(UserId $id, UserState $state): UserView
    {
        $now = new DateTimeImmutable('2026-10-24T12:00:00+00:00');

        return new UserView($id, EmailAddress::fromString('member@example.test'), $state, [], $now, $now);
    }
}
