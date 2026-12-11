<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Postgres;

use App\Adapter\Models\RefreshSessionRecord;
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
use Illuminate\Database\Query\Builder;
use LogicException;
use SensitiveParameter;
use stdClass;

final readonly class PostgresRefreshSessions implements RefreshSessionRepository
{
    private const string DIGESTS = <<<'SQL'
        (select digest from access_session_digests where session_id = s.id and history_ordinal is null) as digest,
        to_json(array(select digest from access_session_digests where session_id = s.id
                      and history_ordinal is not null order by history_ordinal)) as history
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    public function getById(RefreshSessionId $id): ?RefreshSession
    {
        return self::hydrateOne($this->records()->where('s.id', $id->toString())->first());
    }

    public function getByCredential(#[SensitiveParameter] RefreshCredential $refreshCredential): ?RefreshSession
    {
        return self::hydrateOne($this->records()->join('access_session_digests as d', 'd.session_id', '=', 's.id')
            ->where('d.digest', $refreshCredential->digest())->whereNull('d.history_ordinal')->first());
    }

    public function getByUsedCredential(#[SensitiveParameter] RefreshCredential $refreshCredential): ?RefreshSession
    {
        return self::hydrateOne($this->records()->join('access_session_digests as d', 'd.session_id', '=', 's.id')
            ->where('d.digest', $refreshCredential->digest())->whereNotNull('d.history_ordinal')->first());
    }

    /** @return ResultSet<RefreshSession> */
    public function getByUserId(UserId $userId, DateTimeImmutable $at, Pagination $pagination): ResultSet
    {
        // A left join preserves the total even if the requested page has no rows.
        $instant = $at->format('Y-m-d H:i:s.uP');
        $rows = $this->connection->selectFromWriteConnection('with usable as (
            select * from access_refresh_sessions
            where user_id = ? and not revoked and idle_expires_at > ? and absolute_expires_at > ?
        ), page as (
            select * from usable order by created_at, id limit ? offset ?
        ) select totals.total, s.*, '.self::DIGESTS.'
          from (select count(*) as total from usable) totals left join page s on true
          order by s.created_at, s.id', [
            $userId->toString(),
            $instant,
            $instant,
            $pagination->perPage(),
            $pagination->offset()
        ]);
        $sessions = ArrayList::of(RefreshSession::class);
        foreach ($rows as $row) {
            if ($row->id !== null) {
                $sessions->add(self::hydrate($row));
            }
        }

        return ResultSet::strict($pagination->page(), $pagination->perPage(), (int) $rows[0]->total, $sessions);
    }

    public function getAllActiveByUserId(UserId $userId, DateTimeImmutable $at): never
    {
        throw new LogicException('Bulk session mutation is not supported by admin session authority.');
    }

    public function replace(RefreshSession $expected, RefreshSession $replacement): bool
    {
        // This slice accepts only the exact package-generated revocation successor, never a rotation.
        if ($expected->isRevoked() || $replacement != $expected->revoke()) {
            return false;
        }

        return $this->connection->table('access_refresh_sessions')
            ->where('id', $expected->getId()->toString())
            ->where('user_id', $expected->getUserId()->toString())
            ->where('revision', $expected->getRevision())
            ->update(['revoked' => true, 'revision' => $replacement->getRevision()]) === 1;
    }

    private static function hydrateOne(?stdClass $row): ?RefreshSession
    {
        return $row === null ? null : self::hydrate($row);
    }

    private static function hydrate(stdClass $row): RefreshSession
    {
        return StoredRefreshSession::hydrate(new RefreshSessionRecord()->setRawAttributes((array) $row));
    }

    private function records(): Builder
    {
        return $this->connection->table('access_refresh_sessions as s')->useWritePdo()->select('s.*')->selectRaw(self::DIGESTS);
    }
}
