<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Persistence\Transaction\InvitationCommitUnconfirmed;
use App\Adapter\Persistence\Transaction\InvitationUnitOfWork;
use Closure;
use Fight\Common\Adapter\Persistence\Laravel\LaravelTransactionalUnitOfWork;
use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class InvitationUnitOfWorkTest extends TestCase
{
    public function test_returns_the_committed_result(): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('transaction')->willReturnCallback(static fn (Closure $write): mixed => $write());

        self::assertSame('recorded', self::unitOfWork($connection)->commitTransactional(static fn (): string => 'recorded'));
    }

    public function test_failure_before_the_callback_is_not_commit_uncertainty(): void
    {
        $failure = new RuntimeException('before callback');
        $connection = self::createStub(Connection::class);
        $connection->method('transaction')->willThrowException($failure);

        try {
            self::unitOfWork($connection)->commitTransactional(static fn (): never => self::fail('The callback must not run.'));
            self::fail('The original failure must escape.');
        } catch (RuntimeException $reported) {
            self::assertSame($failure, $reported);
        }
    }

    public function test_a_rethrown_callback_failure_is_not_commit_uncertainty(): void
    {
        $failure = new RuntimeException('callback failed');
        $connection = self::createStub(Connection::class);
        $connection->method('transaction')->willReturnCallback(static fn (Closure $write): mixed => $write());

        try {
            self::unitOfWork($connection)->commitTransactional(static fn (): never => throw $failure);
            self::fail('The original failure must escape.');
        } catch (RuntimeException $reported) {
            self::assertSame($failure, $reported);
        }
    }

    public function test_a_transaction_failure_after_the_callback_leaves_the_commit_unconfirmed(): void
    {
        $failure = new RuntimeException('transaction outcome unknown');
        $connection = self::createStub(Connection::class);
        $connection->method('transaction')->willReturnCallback(static function (Closure $write) use ($failure): never {
            $write();

            throw $failure;
        });

        try {
            self::unitOfWork($connection)->commitTransactional(static fn (): string => 'recorded');
            self::fail('The unconfirmed commit must be reported.');
        } catch (InvitationCommitUnconfirmed $reported) {
            self::assertSame($failure, $reported->getPrevious());
        }
    }

    public function test_reports_when_the_underlying_transaction_is_closed(): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('getRawPdo')->willReturn(null);

        self::assertTrue(self::unitOfWork($connection)->isClosed());
    }

    private static function unitOfWork(Connection $connection): InvitationUnitOfWork
    {
        return new InvitationUnitOfWork(new LaravelTransactionalUnitOfWork($connection));
    }
}
