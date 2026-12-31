<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Persistence\Repository\PostgresBootstrapEvidenceRepository;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEligibility;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidence;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Illuminate\Database\PostgresConnection;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PostgresBootstrapEvidenceRepositoryTest extends TestCase
{
    #[DataProvider('installationStates')]
    public function test_eligibility_is_classified_under_the_postgres_write_fence(string $state, BootstrapEligibility $expected): void
    {
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null, 'fixture', '', ['driver' => 'pgsql']])
            ->onlyMethods(['transactionLevel', 'statement', 'select'])->getMock();
        $db->method('transactionLevel')->willReturn($state === 'no transaction' ? 0 : 1);
        $db->expects($state === 'no transaction' ? self::never() : self::once())->method('statement')
            ->with(self::stringContains('IN SHARE ROW EXCLUSIVE MODE NOWAIT'))->willReturn(true);
        $db->method('select')->willReturnCallback(static function (string $sql) use ($state): array {
            if (str_contains($sql, 'pg_catalog.pg_db_role_setting')) {
                return $state === 'restore fenced' ? [(object) ['fenced' => 1]] : [];
            }
            if (str_contains($sql, '"access_bootstrap_installation"')) {
                return $state === 'no sentinel' ? [] : [(object) ['user_id' => $state === 'committed' ? 'recorded' : null]];
            }
            $exists = match ($state) {
                'legacy reservation' => str_contains($sql, '"access_first_admin"'),
                'marked grant'       => str_contains($sql, '"access_activation_grants"'),
                'existing user'      => str_contains($sql, '"access_users"'),
                default              => false
            };

            return [(object) ['exists' => $exists]];
        });

        self::assertSame($expected, new PostgresBootstrapEvidenceRepository($db)->getEligibilityUnderGuard());
    }

    public static function installationStates(): iterable
    {
        yield ['no transaction', BootstrapEligibility::UNKNOWN];
        yield ['no sentinel', BootstrapEligibility::UNKNOWN];
        yield ['committed', BootstrapEligibility::COMMITTED];
        yield ['legacy reservation', BootstrapEligibility::PENDING];
        yield ['marked grant', BootstrapEligibility::PENDING];
        yield ['existing user', BootstrapEligibility::OCCUPIED];
        yield ['restore fenced', BootstrapEligibility::UNKNOWN];
        yield ['fresh sentinel', BootstrapEligibility::ELIGIBLE];
    }

    #[DataProvider('reservationWrites')]
    public function test_permanent_evidence_requires_the_exact_marked_grant_and_unclaimed_installation(bool $marked, int $written): void
    {
        $evidence = new BootstrapEvidence(SystemId::generate(), UserId::generate(), ActivationDeliveryId::generate(), new DateTimeImmutable('2026-12-29T20:00:00.123456Z'));
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])
            ->onlyMethods(['transactionLevel', 'select', 'update'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $db->expects(self::once())->method('select')->with(
            self::stringContains('"access_activation_grants"'),
            [$evidence->userId->toString(), $evidence->activationDeliveryId->toString(), true]
        )->willReturn([(object) ['exists' => $marked]]);
        $db->expects($marked ? self::once() : self::never())->method('update')->with(
            self::stringContains('"user_id" is null'),
            [$evidence->systemId->toString(), $evidence->userId->toString(), $evidence->activationDeliveryId->toString(), '2026-12-29T20:00:00.123456+00:00', true]
        )->willReturn($written);
        if ($written === 0) {
            $this->expectException(LogicException::class);
        }

        new PostgresBootstrapEvidenceRepository($db)->add($evidence);
    }

    public static function reservationWrites(): iterable
    {
        yield 'no mark' => [false, 0];
        yield 'installation already claimed' => [true, 0];
        yield 'evidence committed' => [true, 1];
    }
}
