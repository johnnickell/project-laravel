<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Invitations\IssueInvitationAction;
use App\Adapter\Http\Responder\Api\V1\Invitations\IssueInvitationResponder;
use App\Adapter\Persistence\Transaction\InvitationCommitUnconfirmed;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatchFailed;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class IssueInvitationActionTest extends TestCase
{
    public function test_missing_admitted_input_does_not_dispatch(): void
    {
        $bus = self::createMock(CommandBus::class);
        $bus->expects(self::never())->method('execute');
        $this->expectException(LogicException::class);
        new IssueInvitationAction($bus, new IssueInvitationResponder(), self::createStub(ExceptionHandler::class))->handle(Request::create('/'));
    }

    #[TestWith(['recorded'])]
    #[TestWith(['conflict'])]
    #[TestWith(['commit unconfirmed'])]
    #[TestWith(['publication unconfirmed'])]
    public function test_only_one_dispatch_and_the_original_id_are_used(string $outcome): void
    {
        $actor = UserId::generate();
        $request = Request::create('/api/v1/invitations', 'POST');
        $request->attributes->set(SecurityContext::class, new SecurityContext(new AuthenticatedUserPrincipal(
            $actor,
            RefreshSessionId::generate(),
            1,
            [],
            []
        )));
        $request->attributes->set(ApplicationData::class, new ApplicationData(['email' => 'ordinary@example.test']));
        $id = null;
        $bus = self::createMock(CommandBus::class);
        $bus->expects(self::once())->method('execute')->willReturnCallback(static function (InvitePendingUser $command) use ($actor, $outcome, &$id): void {
            self::assertSame($actor, $command->getActorId());
            self::assertSame('ordinary@example.test', $command->getEmail()->toString());
            $id = $command->getUserId()->toString();
            match ($outcome) {
                'conflict'               => throw new StateConflict('private fixture details'),
                'commit unconfirmed'     => throw new InvitationCommitUnconfirmed('private fixture details'),
                'publication unconfirmed' => throw new EventDispatchFailed([]),
                default                  => null
            };
        });
        if ($outcome === 'conflict') {
            $this->expectExceptionObject(new StateConflict());
        }
        $errors = self::createMock(ExceptionHandler::class);
        $errors->expects($outcome === 'recorded' || $outcome === 'conflict' ? self::never() : self::once())->method('report');
        $response = new IssueInvitationAction($bus, new IssueInvitationResponder(), $errors)->handle($request);
        if ($outcome === 'recorded') {
            self::assertSame(201, $response->getStatusCode());
            self::assertSame(['status' => 'success', 'data' => ['user_id' => $id]], $response->getData(true));
        } else {
            self::assertSame(500, $response->getStatusCode());
            self::assertSame([
                'status'  => 'error',
                'message' => 'The invitation may have been recorded. Do not submit it again.',
                'data'    => ['user_id' => $id]
            ], $response->getData(true));
            self::assertFalse($response->headers->has('Retry-After'));
        }
    }
}
