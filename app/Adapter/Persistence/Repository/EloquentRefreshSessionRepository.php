<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository;

use App\Adapter\Models\RefreshSessionRecord;
use App\Adapter\Persistence\Postgres\StoredActivationGrant;
use App\Adapter\Persistence\Postgres\StoredRefreshSession;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use LogicException;
use SensitiveParameter;

final readonly class EloquentRefreshSessionRepository implements RefreshSessionRepository
{
    // These projections keep credential history and authority in the same statement snapshot.
    private const string DIGESTS = <<<'SQL'
        (select digest from access_session_digests where session_id = access_refresh_sessions.id and history_ordinal is null) as digest,
        to_json(array(select digest from access_session_digests where session_id = access_refresh_sessions.id
                      and history_ordinal is not null order by history_ordinal)) as history
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    public function getById(RefreshSessionId $id): ?RefreshSession
    {
        return self::hydrateOne($this->records()->whereKey($id->toString())->first());
    }

    public function getByCredential(#[SensitiveParameter] RefreshCredential $refreshCredential): ?RefreshSession
    {
        $records = $this->records();
        $records->getQuery()->join('access_session_digests as d', 'd.session_id', '=', 'access_refresh_sessions.id')
            ->where('d.digest', $refreshCredential->digest())->whereNull('d.history_ordinal');

        return self::hydrateOne($records->first());
    }

    public function getByUsedCredential(#[SensitiveParameter] RefreshCredential $refreshCredential): ?RefreshSession
    {
        $records = $this->records();
        $records->getQuery()->join('access_session_digests as d', 'd.session_id', '=', 'access_refresh_sessions.id')
            ->where('d.digest', $refreshCredential->digest())->whereNotNull('d.history_ordinal');

        return self::hydrateOne($records->first());
    }

    /** @return ResultSet<RefreshSession> */
    public function getByUserId(UserId $userId, DateTimeImmutable $at, Pagination $pagination): ResultSet
    {
        $instant = $at->format('Y-m-d H:i:s.uP');
        $records = $this->records()->where('user_id', $userId->toString())->where('revoked', false)
            ->where('idle_expires_at', '>', $instant)->where('absolute_expires_at', '>', $instant);
        $records->getQuery()->orderBy('created_at')->orderBy('id');
        $page = $records->paginate($pagination->perPage(), page: $pagination->page());
        $sessions = ArrayList::of(RefreshSession::class);
        // Rows added after the count cannot make the page exceed its reported total.
        $remaining = max(0, $page->total() - $pagination->offset());
        foreach (array_slice($page->items(), 0, $remaining) as $record) {
            $sessions->add(StoredRefreshSession::hydrate($record));
        }

        return ResultSet::strict($pagination->page(), $pagination->perPage(), $page->total(), $sessions);
    }

    public function getAllActiveByUserId(UserId $userId, DateTimeImmutable $at): never
    {
        throw new LogicException('Bulk session mutation is not supported by admin session authority.');
    }

    public function replace(RefreshSession $expected, RefreshSession $replacement): bool
    {
        if ($expected->isRevoked()) {
            return false;
        }
        if ($replacement->isRevoked()) {
            return $replacement == $expected->revoke()
                && $this->current($expected)->update(['revoked' => true, 'revision' => $replacement->getRevision()]) === 1;
        }

        return $this->rotate($expected, $replacement);
    }

    private static function hydrateOne(?RefreshSessionRecord $record): ?RefreshSession
    {
        return $record === null ? null : StoredRefreshSession::hydrate($record);
    }

    private function rotate(RefreshSession $expected, RefreshSession $replacement): bool
    {
        $at = $replacement->getLastActivityAt();
        if (
            ! $replacement->getId()->equals($expected->getId()) || ! $replacement->getUserId()->equals($expected->getUserId())
            || $replacement->getAuthenticationVersion() !== $expected->getAuthenticationVersion()
            || $replacement->isRemembered() !== $expected->isRemembered()
            || $replacement->getCreatedAt() != $expected->getCreatedAt()
            || $replacement->getAbsoluteExpiresAt() != $expected->getAbsoluteExpiresAt()
            || $replacement->getRevision() !== $expected->getRevision() + 1
            || $replacement->getCredentialDigest() === $expected->getCredentialDigest()
            || $at < $expected->getLastActivityAt() || ! $expected->isUsableAt($at)
        ) {
            return false;
        }
        if ($this->connection->transactionLevel() === 0) {
            throw new LogicException('Session rotation requires a transaction.');
        }

        return $this->connection->transaction(function () use ($expected, $replacement, $at): bool {
            $instant = StoredActivationGrant::timestamp($at);
            $updated = $this->current($expected)->update([
                'last_activity_at' => $instant,
                'rotated_at'       => $instant,
                'idle_expires_at'  => StoredActivationGrant::timestamp($replacement->getIdleExpiresAt()),
                'revision'         => $replacement->getRevision()
            ]);
            if ($updated !== 1) {
                return false;
            }
            // The session update holds the family row lock until commit. Append exactly its former current digest.
            $id = $expected->getId()->toString();
            $digests = $this->connection->table('access_session_digests')->where('session_id', $id);
            $ordinal = (int) ((clone $digests)->max('history_ordinal') ?? -1) + 1;
            if ($digests->whereNull('history_ordinal')->where('digest', $expected->getCredentialDigest())->update(['history_ordinal' => $ordinal]) !== 1) {
                throw new LogicException('The expected current session digest no longer matches storage.');
            }
            $this->connection->table('access_session_digests')->insert(['session_id' => $id, 'digest' => $replacement->getCredentialDigest()]);

            return true;
        });
    }

    /** @return Builder<RefreshSessionRecord> */
    private function current(RefreshSession $expected): Builder
    {
        return $this->query()->whereKey($expected->getId()->toString())
            ->where('user_id', $expected->getUserId()->toString())
            ->where('revision', $expected->getRevision());
    }

    /** @return Builder<RefreshSessionRecord> */
    private function records(): Builder
    {
        $records = $this->query();
        $records->getQuery()->select('access_refresh_sessions.*')->selectRaw(self::DIGESTS);

        return $records;
    }

    /** @return Builder<RefreshSessionRecord> */
    private function query(): Builder
    {
        return new Builder($this->connection->query()->useWritePdo())->setModel(new RefreshSessionRecord());
    }
}
