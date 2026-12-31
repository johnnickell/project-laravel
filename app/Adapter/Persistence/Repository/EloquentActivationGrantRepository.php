<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository;

use App\Adapter\Models\ActivationGrantRecord;
use App\Adapter\Persistence\Postgres\StoredActivationGrant;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Exception\ActivationDeliveryNotRetryableException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Exception\CredentialDeliveryTransitionException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Stores activation generations and their guarded delivery transitions.
 */
final readonly class EloquentActivationGrantRepository implements ActivationGrantRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function findDue(DateTimeImmutable $at, int $limit): array
    {
        $records = $this->recoverable()->where('expires_at', '>', StoredActivationGrant::timestamp($at))
            ->where('next_attempt_at', '<=', StoredActivationGrant::timestamp($at));
        $records->getQuery()->orderBy('next_attempt_at')->orderBy('delivery_id')->limit($limit);

        return $records->get()->map(
            static function (ActivationGrantRecord $row): DueCredentialDelivery {
                $grant = StoredActivationGrant::hydrate($row);
                $work = $grant->getDelivery();

                return new DueCredentialDelivery(
                    $grant->purpose(),
                    $work->getId(),
                    $grant->getUserId(),
                    $work->getNextAttemptAt(),
                    $grant->getRevision(),
                    $work->getStatus()
                );
            }
        )->all();
    }

    public function findExpired(DateTimeImmutable $at, int $limit): array
    {
        $records = $this->recoverable()->where('expires_at', '<=', StoredActivationGrant::timestamp($at));
        $records->getQuery()->orderBy('expires_at')->orderBy('delivery_id')->limit($limit);

        return $records->get()->map(
            static function (ActivationGrantRecord $row): ExpiredCredentialDelivery {
                $grant = StoredActivationGrant::hydrate($row);
                $work = $grant->getDelivery();

                return new ExpiredCredentialDelivery(
                    $grant->purpose(),
                    $work->getId(),
                    $grant->getUserId(),
                    null,
                    $grant->getExpiresAt(),
                    $grant->getRevision(),
                    $work->getStatus()
                );
            }
        )->all();
    }

    public function getById(ActivationGrantId $activationGrantId): ?ActivationGrant
    {
        return $this->find('id', $activationGrantId->toString());
    }

    public function getByDeliveryId(ActivationDeliveryId $activationDeliveryId): ?ActivationGrant
    {
        return $this->find('delivery_id', $activationDeliveryId->toString());
    }

    public function getLatestByUserId(UserId $userId): ?ActivationGrant
    {
        $row = $this->current($userId)->first();

        return $row === null ? null : StoredActivationGrant::hydrate($row);
    }

    public function add(ActivationGrant $activationGrant): bool
    {
        $this->requireTransaction();
        $work = $activationGrant->getDelivery();

        return $activationGrant->isIssued() && $activationGrant->getRevision() === 0 && $work->isPristine()
            && $activationGrant->ownsDelivery($work->getId(), $activationGrant->getUserId())
            && $this->table()->insertOrIgnore(StoredActivationGrant::fields($activationGrant)) === 1;
    }

    public function replace(ActivationGrant $predecessor, ActivationGrant $replacement): bool
    {
        $this->requireTransaction();
        $query = $this->current($predecessor->getUserId());
        $query->getQuery()->lockForUpdate();
        $row = $query->first();
        if ($row === null) {
            return false;
        }
        $stored = StoredActivationGrant::hydrate($row);
        if (StoredActivationGrant::fields($stored) !== StoredActivationGrant::fields($predecessor)) {
            return false;
        }
        $consumedAt = $replacement->getConsumedAt();
        if ($consumedAt === null) {
            $next = $this->nextDelivery($stored, $replacement);
        } elseif ($stored->getOrigin() === ActivationOrigin::PRIVATE_INVITATION && $stored->isUsableAt($consumedAt)) {
            $next = $stored->consume($consumedAt);
        } else {
            return false;
        }
        $fields = StoredActivationGrant::fields($replacement);
        if ($next === null || $next->getRevision() !== $stored->getRevision() + 1 || StoredActivationGrant::fields($next) !== $fields) {
            return false;
        }

        return $query->update($fields) === 1;
    }

    /**
     * Replaces the current grant with its terminal state and inserts the successor
     */
    public function replaceWithSuccessor(
        ActivationGrant $predecessor,
        ActivationGrant $terminalPredecessor,
        ActivationGrant $successor
    ): bool {
        $this->requireTransaction();
        $userId = $predecessor->getUserId();
        $user = $this->connection->table('access_users')->where('id', $userId->toString())->lockForUpdate()
            ->first(['state', 'canonical_email']);
        if (
            $user === null || $user->state !== UserState::PENDING_ACTIVATION->value
            || $user->canonical_email !== $successor->getDelivery()->getEmail()->canonical()
            || ! $predecessor->isBootstrap() || ! $successor->isBootstrap()
            || ! $successor->getUserId()->equals($userId) || $successor->getOrigin() !== $predecessor->getOrigin()
            || ! $successor->isIssued() || $successor->getRevision() !== 0 || ! $successor->getDelivery()->isPristine()
        ) {
            return false;
        }

        // Obtain write lock mode before the authoritative live expiry check.
        $this->connection->statement('LOCK TABLE access_activation_grants IN ROW EXCLUSIVE MODE');
        $query = $this->current($userId);
        $query->getQuery()->lockForUpdate();
        $row = $query->first();
        $revokedAt = $terminalPredecessor->getRevokedAt();
        $terminal = StoredActivationGrant::fields($terminalPredecessor);
        if (
            $row === null || $revokedAt === null || ! $predecessor->canResendAt($revokedAt)
            || StoredActivationGrant::fields(
                StoredActivationGrant::hydrate($row)
            ) !== StoredActivationGrant::fields($predecessor)
            || StoredActivationGrant::fields($predecessor->revoke($revokedAt)) !== $terminal
        ) {
            return false;
        }
        if ($query->whereRaw('expires_at > clock_timestamp()')->update($terminal + ['superseded' => true]) !== 1) {
            return false;
        }

        // An insert failure throws so the caller rolls back the predecessor write as well.
        if (! $this->table()->insert(StoredActivationGrant::fields($successor))) {
            throw new LogicException('The bootstrap successor could not be stored.');
        }

        return true;
    }

    public function addSuccessor(ActivationGrant $successor): never
    {
        throw new LogicException('Invitation reissue is outside first-admin bootstrap.');
    }

    private function nextDelivery(ActivationGrant $current, ActivationGrant $replacement): ?ActivationGrant
    {
        $work = $replacement->getDelivery();
        $token = $current->getDelivery()->getClaimToken();
        $at = $work->getLastOutcomeAt();
        try {
            if ($work->getStatus() === CredentialDeliveryStatus::EXPIRED) {
                $expired = $current->expireDeliveryAt($current->getExpiresAt());
                if (StoredActivationGrant::fields($expired) === StoredActivationGrant::fields($replacement)) {
                    return $expired;
                }
            }

            return match ($work->getStatus()) {
                CredentialDeliveryStatus::CLAIMED => $work->getClaimToken() && $work->getClaimedAt() && $work->getLeaseUntil() ? $current->claimDelivery($work->getClaimToken(), $work->getClaimedAt(), $work->getLeaseUntil()) : null,
                CredentialDeliveryStatus::DELIVERED => $token && $at ? $current->confirmDelivery($token, $at) : null,
                CredentialDeliveryStatus::RETRY_PENDING, CredentialDeliveryStatus::EXPIRED => $token && $at && $work->getLastFailure() ? $current->failDelivery($token, $at, $work->getLastFailure()) : null,
                CredentialDeliveryStatus::PENDING => $current->requestDeliveryRetry(),
                CredentialDeliveryStatus::PERMANENT_FAILURE => $token && $at ? $current->failDeliveryPermanently($token, $at) : null,
                default => null
            };
        } catch (CredentialDeliveryTransitionException | ActivationDeliveryNotRetryableException) {
            return null;
        }
    }

    private function requireTransaction(): void
    {
        if ($this->connection->transactionLevel() === 0) {
            throw new LogicException('Invitation writes require a transaction.');
        }
    }

    private function find(string $key, string $id): ?ActivationGrant
    {
        $row = $this->table()->where($key, $id)->first();

        return $row === null ? null : StoredActivationGrant::hydrate($row);
    }

    /** @return Builder<ActivationGrantRecord> */
    private function current(UserId $userId): Builder
    {
        return $this->table()->where('user_id', $userId->toString())->where('superseded', false);
    }

    /** @return Builder<ActivationGrantRecord> */
    private function table(): Builder
    {
        return new Builder($this->connection->query()->useWritePdo())->setModel(new ActivationGrantRecord());
    }

    /** @return Builder<ActivationGrantRecord> */
    private function recoverable(): Builder
    {
        return $this->table()->where('recoverable', true);
    }
}
