<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Console\RecoverInvitationsCommand;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Command\AsynchronousCommandBus;
use Illuminate\Console\Command;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class InvitationConsoleTest extends TestCase
{
    public function test_recovery_uses_one_clock_read_and_queues_only_exact_bounded_work(): void
    {
        $at = new DateTimeImmutable('2026-12-10T15:00:00.456789Z');
        $due = new DueCredentialDelivery('activation', ActivationDeliveryId::generate(), UserId::generate(), $at, 0, CredentialDeliveryStatus::PENDING);
        $expired = new ExpiredCredentialDelivery('activation', ActivationDeliveryId::generate(), UserId::generate(), null, $at, 0, CredentialDeliveryStatus::PENDING);
        $grants = self::createMock(ActivationGrantRepository::class);
        $grants->expects(self::once())->method('findExpired')->with($at, 20)->willReturn([$expired]);
        $grants->expects(self::once())->method('findDue')->with($at, 20)->willReturn([$due]);
        $queue = self::createMock(AsynchronousCommandBus::class);
        $commands = [];
        $queue->expects(self::exactly(2))->method('execute')->willReturnCallback(static function ($command) use (&$commands): void {
            $commands[] = $command;
        });
        $entry = $this->recovery($grants, $queue, $at);

        self::assertSame(0, $entry->run(new ArrayInput([]), new BufferedOutput()));
        self::assertInstanceOf(ExpireInvitationDelivery::class, $commands[0]);
        self::assertSame($expired->getDeliveryId(), $commands[0]->getActivationDeliveryId());
        self::assertInstanceOf(DeliverUserInvitation::class, $commands[1]);
        self::assertSame($due->getDeliveryId(), $commands[1]->getActivationDeliveryId());
    }

    public function test_recovery_handles_storage_loss_without_printing_storage_diagnostics(): void
    {
        $grants = self::createStub(ActivationGrantRepository::class);
        $grants->method('findExpired')->willThrowException(new RuntimeException('private storage diagnostics'));
        $queue = self::createMock(AsynchronousCommandBus::class);
        $queue->expects(self::never())->method('execute');
        $out = new BufferedOutput();
        $entry = $this->recovery($grants, $queue, new DateTimeImmutable());

        self::assertSame(1, $entry->run(new ArrayInput([]), $out));
        $diagnostic = $out->fetch();
        self::assertStringContainsString('inspect durable work', $diagnostic);
        self::assertStringNotContainsString('private storage diagnostics', $diagnostic);
    }

    public function test_non_console_recovery_fails_closed(): void
    {
        $web = self::createStub(Application::class);
        $web->method('runningInConsole')->willReturn(false);
        $entry = new RecoverInvitationsCommand();
        $entry->setLaravel($web);
        $grants = self::createMock(ActivationGrantRepository::class);
        $grants->expects(self::never())->method('findDue');
        self::assertSame(1, $entry->handle($grants, self::createStub(Clock::class), self::createStub(AsynchronousCommandBus::class)));
    }

    private function recovery(ActivationGrantRepository $grants, AsynchronousCommandBus $queue, DateTimeImmutable $at): Command
    {
        $app = new Application();
        $clock = self::createMock(Clock::class);
        $clock->expects(self::once())->method('now')->willReturn($at);
        $app->instance(Clock::class, $clock);
        $app->instance(ActivationGrantRepository::class, $grants);
        $app->instance(AsynchronousCommandBus::class, $queue);

        $entry = new RecoverInvitationsCommand();
        $entry->setLaravel($app);

        return $entry;
    }
}
