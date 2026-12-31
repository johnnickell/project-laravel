<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Models\ActivationGrantRecord;
use App\Adapter\Persistence\Postgres\StoredActivationGrant;
use App\Adapter\Persistence\Repository\EloquentActivationGrantRepository;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryFailure;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\PostgresConnection;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EloquentActivationGrantRepositoryTest extends TestCase
{
    private ?ConnectionResolverInterface $previousResolver;

    protected function setUp(): void
    {
        $this->previousResolver = Model::getConnectionResolver();
        $resolver = new ConnectionResolver(['test' => new PostgresConnection(null)]);
        $resolver->setDefaultConnection('test');
        Model::setConnectionResolver($resolver);
    }

    protected function tearDown(): void
    {
        if ($this->previousResolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->previousResolver);
        }
    }

    public function test_insert_refuses_to_write_outside_the_package_transaction(): void
    {
        $db = new PostgresConnection(null);
        $this->expectException(LogicException::class);

        new EloquentActivationGrantRepository($db)->add(self::issued());
    }

    public function test_first_generation_is_unique_and_direct_successor_insertion_is_refused(): void
    {
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])->onlyMethods(['affectingStatement', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $db->expects(self::exactly(2))->method('affectingStatement')->with(self::stringContains('on conflict do nothing'), self::isArray())->willReturnOnConsecutiveCalls(1, 0);
        $repo = new EloquentActivationGrantRepository($db);
        $grant = self::issued();
        self::assertTrue($repo->add($grant));
        self::assertFalse($repo->add($grant));
        $this->expectException(LogicException::class);
        $repo->addSuccessor($grant);
    }

    public function test_replacing_an_unpersisted_generation_cannot_create_work(): void
    {
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])->onlyMethods(['select', 'update', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $db->method('select')->willReturn([]);
        $db->expects(self::never())->method('update');
        $grant = self::issued();

        self::assertFalse(new EloquentActivationGrantRepository($db)->replace($grant, $grant));
    }

    public function test_replacement_rejects_a_fabricated_early_claim(): void
    {
        $grant = self::issued();
        $now = self::now();
        $claimed = $grant->claimDelivery(CredentialDeliveryClaimToken::generate(), $now, $now->modify('+5 minutes'));
        $row = (object) StoredActivationGrant::fields($claimed);
        $data = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
        $data['delivery']['claimed'] = $now->modify('-1 second')->format(DATE_ATOM);
        $row->state = json_encode($data, JSON_THROW_ON_ERROR);
        $db = $this->updateConnection($grant);
        $db->expects(self::never())->method('update');

        self::assertFalse(new EloquentActivationGrantRepository($db)->replace($grant, StoredActivationGrant::hydrate(new ActivationGrantRecord()->setRawAttributes((array) $row))));
        $fresh = $this->updateConnection($grant);
        $fresh->expects(self::never())->method('update');
        self::assertFalse(new EloquentActivationGrantRepository($fresh)->replace($grant, $grant));
    }

    public function test_selects_only_exact_due_or_expired_rows_and_exposes_safe_discovery(): void
    {
        $grant = self::issued();
        $id = $grant->getDelivery()->getId()->toString();
        $user = $grant->getUserId()->toString();
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])->onlyMethods(['select'])->getMock();
        $db->expects(self::exactly(5))->method('select')->willReturnCallback(static function (string $sql, array $bindings) use ($grant, $id, $user): array {
            if (str_contains($sql, 'order by')) {
                self::assertStringContainsString('"recoverable" = ?', $sql);
                self::assertStringContainsString('"expires_at"', $sql);
                self::assertStringContainsString('"delivery_id" asc limit 1', $sql);
                self::assertSame(true, $bindings[0]);
            } elseif (! in_array($bindings[0], [$grant->getId()->toString(), $user, $id], true)) {
                self::fail('Lookup omitted the exact generation or owner.');
            }

            return [(object) StoredActivationGrant::fields($grant)];
        });
        $repo = new EloquentActivationGrantRepository($db);
        $due = $repo->findDue(self::now(), 1)[0]->toArray();
        $expired = $repo->findExpired($grant->getExpiresAt(), 1)[0]->toArray();
        self::assertSame($id, $due['delivery_id']);
        self::assertSame($id, $expired['delivery_id']);
        self::assertArrayNotHasKey('material', $due);
        self::assertArrayNotHasKey('material', $expired);
        self::assertSame($grant->getId()->toString(), $repo->getById($grant->getId())->getId()->toString());
        self::assertSame($id, $repo->getByDeliveryId($grant->getDelivery()->getId())->getDelivery()->getId()->toString());
        self::assertSame($user, $repo->getLatestByUserId($grant->getUserId())->getUserId()->toString());
    }

    public function test_stale_claim_cannot_overwrite_a_successor_even_when_identifiers_match(): void
    {
        $initial = self::issued();
        $at = self::now()->modify('+1 second');
        $stored = $initial->claimDelivery(CredentialDeliveryClaimToken::generate(), $at, $at->modify('+5 minutes'));
        $db = $this->updateConnection($stored);
        $db->expects(self::never())->method('update');

        self::assertFalse(new EloquentActivationGrantRepository($db)->replace($initial, $stored));
    }

    public function test_terminal_failure_cannot_skip_package_backoff(): void
    {
        $initial = self::issued();
        $expires = $initial->getExpiresAt();
        $token = CredentialDeliveryClaimToken::generate();
        $at = self::now();
        $claimed = $initial->claimDelivery($token, $at, $at->modify('+5 minutes'));
        $expiry = $claimed->expireDeliveryAt($expires);
        $row = (object) StoredActivationGrant::fields($expiry);
        $data = json_decode($row->state, true, flags: JSON_THROW_ON_ERROR);
        $data['delivery']['outcome'] = StoredActivationGrant::timestamp($at);
        $data['delivery']['failure'] = CredentialDeliveryFailure::RETRYABLE_PROVIDER->value;
        $row->state = json_encode($data, JSON_THROW_ON_ERROR);
        $db = $this->updateConnection($claimed);
        $db->expects(self::never())->method('update');

        self::assertFalse(new EloquentActivationGrantRepository($db)->replace($claimed, StoredActivationGrant::hydrate(new ActivationGrantRecord()->setRawAttributes((array) $row))));
    }

    public function test_consumed_invitation_cannot_be_written_again_using_its_current_revision(): void
    {
        $consumed = self::issued()->consume(self::now()->modify('+1 second'));
        $db = $this->updateConnection($consumed);
        $db->expects(self::never())->method('update');

        self::assertFalse(new EloquentActivationGrantRepository($db)->replace($consumed, $consumed));
    }

    #[DataProvider('transitions')]
    public function test_exact_invitation_transitions_reach_the_guarded_write(ActivationGrant $expected, ActivationGrant $next): void
    {
        $db = $this->updateConnection($expected);
        $db->expects(self::once())->method('update')->willReturn(1);

        self::assertTrue(new EloquentActivationGrantRepository($db)->replace($expected, $next));
    }

    #[DataProvider('successorOutcomes')]
    public function test_bootstrap_successor_is_fenced_by_exact_live_generation(string $outcome): void
    {
        $issued = self::issued(bootstrap: true);
        $now = self::now();
        $token = CredentialDeliveryClaimToken::generate();
        $failed = $issued->claimDelivery($token, $now, $now->modify('+5 minutes'))
            ->failDeliveryPermanently($token, $now->modify('+1 second'));
        $resendAt = $now->modify('+2 seconds');
        $terminal = $failed->revoke($resendAt);
        $email = $failed->getDelivery()->getEmail();
        $successor = ActivationGrant::issue(
            $failed->getOrigin(),
            $failed->getUserId(),
            ActivationCredential::fromString('successor-only-test-material'),
            $resendAt,
            $resendAt->modify('+7 days'),
            $email,
            'successor-test-ciphertext',
            bootstrap: true
        );
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])
            ->onlyMethods(['select', 'statement', 'update', 'insert', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $db->method('select')->willReturnCallback(static function (string $sql) use ($outcome, $email, $issued, $failed): array {
            self::assertStringContainsString('for update', $sql);
            if (str_contains($sql, '"access_users"')) {
                return $outcome === 'missing user' ? [] : [(object) ['state' => 'pending_activation', 'canonical_email' => $email->canonical()]];
            }

            return [(object) StoredActivationGrant::fields($outcome === 'stale generation' ? $issued : $failed)];
        });
        $db->expects($outcome === 'missing user' ? self::never() : self::once())->method('statement')
            ->with('LOCK TABLE access_activation_grants IN ROW EXCLUSIVE MODE')->willReturn(true);
        $mayUpdate = in_array($outcome, ['expired', 'replaced', 'insert refused'], true);
        $db->expects($mayUpdate ? self::once() : self::never())->method('update')
            ->with(self::stringContains('expires_at > clock_timestamp()'))->willReturn($outcome === 'expired' ? 0 : 1);
        $mayInsert = in_array($outcome, ['replaced', 'insert refused'], true);
        $db->expects($mayInsert ? self::once() : self::never())->method('insert')
            ->with(self::stringContains('"access_activation_grants"'), self::callback(static fn (array $bindings): bool => in_array($successor->getDelivery()->getId()->toString(), $bindings, true) && in_array(true, $bindings, true)))
            ->willReturn($outcome === 'replaced');
        if ($outcome === 'insert refused') {
            $this->expectException(LogicException::class);
        }

        self::assertSame($outcome === 'replaced', new EloquentActivationGrantRepository($db)->replaceWithSuccessor($failed, $terminal, $successor));
    }

    public static function successorOutcomes(): iterable
    {
        foreach (['missing user', 'stale generation', 'expired', 'replaced', 'insert refused'] as $outcome) {
            yield $outcome => [$outcome];
        }
    }

    public static function transitions(): iterable
    {
        $initial = self::issued();
        $token = CredentialDeliveryClaimToken::generate();
        $at = self::now()->modify('+1 second');
        $claimed = $initial->claimDelivery($token, $at, $at->modify('+5 minutes'));
        $outcome = $at->modify('+1 second');
        yield 'claim' => [$initial, $claimed];
        $delivered = $claimed->confirmDelivery($token, $outcome);
        yield 'successful delivery' => [$claimed, $delivered];
        yield 'explicit redemption' => [$delivered, $delivered->consume($outcome->modify('+1 second'))];
        yield 'transient provider failure' => [$claimed, $claimed->failDelivery($token, $outcome, CredentialDeliveryFailure::RETRYABLE_PROVIDER)];
        yield 'permanent failure' => [$claimed, $claimed->failDeliveryPermanently($token, $outcome)];
        yield 'expiry without an earlier attempt' => [$initial, $initial->expireDeliveryAt($initial->getExpiresAt())];
        $expires = $initial->getExpiresAt();
        $nearExpiry = $expires->modify('-2 seconds');
        $lateClaim = $initial->claimDelivery($token, $nearExpiry, $expires);
        yield 'terminal transient failure' => [$lateClaim, $lateClaim->failDelivery($token, $nearExpiry, CredentialDeliveryFailure::RETRYABLE_PROVIDER)];
    }

    private function updateConnection(ActivationGrant $stored): PostgresConnection
    {
        $db = $this->getMockBuilder(PostgresConnection::class)->setConstructorArgs([null])
            ->onlyMethods(['select', 'update', 'transactionLevel'])->getMock();
        $db->method('transactionLevel')->willReturn(1);
        $db->expects(self::once())->method('select')->willReturnCallback(static function (string $sql, array $bindings) use ($stored): array {
            self::assertStringContainsString('for update', $sql);
            self::assertSame([$stored->getUserId()->toString(), false], $bindings);

            return [(object) StoredActivationGrant::fields($stored)];
        });

        return $db;
    }

    private static function issued(bool $bootstrap = false): ActivationGrant
    {
        $at = self::now();

        return ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            UserId::generate(),
            ActivationCredential::fromString('only-test-material'),
            $at,
            $at->modify('+7 days'),
            EmailAddress::fromString('unit@example.test'),
            'synthetic-ciphertext',
            bootstrap: $bootstrap
        );
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-10T15:00:00.456789Z');
    }
}
