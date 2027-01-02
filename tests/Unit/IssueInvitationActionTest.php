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
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatchFailed;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Illuminate\Http\Request;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class IssueInvitationActionTest extends TestCase
{
    public function test_missing_admitted_input_does_not_dispatch(): void
    {
        $bus = self::createMock(CommandBus::class);
        $bus->expects(self::never())->method('execute');
        $this->expectException(LogicException::class);
        new IssueInvitationAction($bus, new IssueInvitationResponder(), self::createStub(SafeHttpDiagnostics::class))->handle(Request::create('/'));
    }

    #[TestWith([null], 'recorded')]
    #[TestWith([new StateConflict('private fixture details')], 'conflict')]
    #[TestWith([new InvitationCommitUnconfirmed('private fixture details')], 'commit unconfirmed')]
    #[TestWith([new EventDispatchFailed([])], 'delivery wakeup failed')]
    #[TestWith([new EventDispatchFailed([]), true], 'delivery wakeup and diagnostics failed')]
    public function test_only_one_dispatch_and_the_original_id_are_used(?Throwable $failure, bool $diagnosticsFail = false): void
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
        $bus->expects(self::once())->method('execute')->willReturnCallback(static function (InvitePendingUser $command) use ($actor, $failure, &$id): void {
            self::assertSame($actor, $command->getActorId());
            self::assertSame('ordinary@example.test', $command->getEmail()->toString());
            $id = $command->getUserId()->toString();
            if ($failure !== null) {
                throw $failure;
            }
        });
        $diagnostics = self::createMock(SafeHttpDiagnostics::class);
        if ($failure === null || $failure instanceof StateConflict) {
            $diagnostics->expects(self::never())->method('report');
        } else {
            $report = $diagnostics->expects(self::once())->method('report')->with(self::identicalTo($failure));
            if ($diagnosticsFail) {
                $report->willThrowException(new RuntimeException('private diagnostics context'));
            }
        }
        if ($failure instanceof StateConflict) {
            $this->expectExceptionObject(new StateConflict());
        }
        $response = new IssueInvitationAction($bus, new IssueInvitationResponder(), $diagnostics)->handle($request);
        if (! $failure instanceof InvitationCommitUnconfirmed) {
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
