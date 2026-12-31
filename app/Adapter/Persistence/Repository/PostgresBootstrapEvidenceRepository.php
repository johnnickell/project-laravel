<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository;

use App\Adapter\Persistence\Postgres\StoredActivationGrant;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEligibility;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidence;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidenceRepository;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Guards and records permanent bootstrap evidence on the PostgreSQL installation
 */
final readonly class PostgresBootstrapEvidenceRepository implements BootstrapEvidenceRepository
{
    /**
     * Constructs PostgresBootstrapEvidenceRepository
     */
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Checks bootstrap eligibility under the installation lock
     */
    public function getEligibilityUnderGuard(): BootstrapEligibility
    {
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 1) {
            return BootstrapEligibility::UNKNOWN;
        }
        // Freeze eligibility and catalog writers, including inserts when these tables are empty.
        $this->connection->statement(<<<'SQL'
            LOCK TABLE access_bootstrap_installation, access_first_admin, access_users, access_user_roles,
                access_roles, access_permissions, access_role_permissions, access_activation_grants
            IN SHARE ROW EXCLUSIVE MODE NOWAIT
            SQL);

        $installation = $this->connection->table('access_bootstrap_installation')->useWritePdo()->first();
        if ($installation === null) {
            return BootstrapEligibility::UNKNOWN;
        }
        if ($installation->user_id !== null) {
            return BootstrapEligibility::COMMITTED;
        }
        if (
            $this->connection->table('access_first_admin')->useWritePdo()->exists()
            || $this->connection->table('access_activation_grants')->useWritePdo()->where('bootstrap', true)->exists()
        ) {
            return BootstrapEligibility::PENDING;
        }

        if ($this->connection->table('access_users')->useWritePdo()->exists()) {
            return BootstrapEligibility::OCCUPIED;
        }

        // The database catalog marker survives restore into this target and does not depend on session settings.
        $restoreFence = $this->connection->selectOne(<<<'SQL'
            SELECT 1 FROM pg_catalog.pg_db_role_setting
            WHERE setdatabase = (SELECT oid FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database())
                AND setrole = 0 AND 'fight.bootstrap_restore=blocked' = ANY(setconfig)
            SQL, [], false);

        return $restoreFence === null ? BootstrapEligibility::ELIGIBLE : BootstrapEligibility::UNKNOWN;
    }

    /**
     * Records the original bootstrap invitation as permanent installation evidence
     */
    public function add(BootstrapEvidence $evidence): void
    {
        if (
            $this->connection->transactionLevel() !== 1
            || ! $this->connection->table('access_activation_grants')->useWritePdo()
                ->where('user_id', $evidence->userId->toString())
                ->where('delivery_id', $evidence->activationDeliveryId->toString())->where('bootstrap', true)->exists()
            || $this->connection->table('access_bootstrap_installation')
                ->where('singleton', true)->whereNull('user_id')->update([
                    'system_id'              => $evidence->systemId->toString(),
                    'user_id'                => $evidence->userId->toString(),
                    'activation_delivery_id' => $evidence->activationDeliveryId->toString(),
                    'occurred_at'            => StoredActivationGrant::timestamp($evidence->occurredAt)
                ]) !== 1
        ) {
            throw new LogicException('The permanent bootstrap evidence could not be recorded.');
        }
    }
}
