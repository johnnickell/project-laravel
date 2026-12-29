<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository;

use App\Adapter\Persistence\Postgres\StoredActivationGrant;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEligibility;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidence;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidenceRepository;
use Illuminate\Database\Connection;
use LogicException;

final readonly class PostgresBootstrapEvidenceRepository implements BootstrapEvidenceRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function getEligibilityUnderGuard(): BootstrapEligibility
    {
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 1) {
            return BootstrapEligibility::UNKNOWN;
        }
        // Freeze eligibility and catalog writers, including inserts when these tables are empty.
        $this->connection->statement(
            'LOCK TABLE access_bootstrap_installation, access_first_admin, access_users, access_user_roles, '.'access_roles, access_permissions, access_role_permissions, access_activation_grants '.'IN SHARE ROW EXCLUSIVE MODE NOWAIT'
        );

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

        return $this->connection->table('access_users')->useWritePdo()->exists() ? BootstrapEligibility::OCCUPIED : BootstrapEligibility::ELIGIBLE;
    }

    public function add(BootstrapEvidence $evidence): void
    {
        if (
            $this->connection->transactionLevel() !== 1
            || ! $this->connection->table('access_activation_grants')->useWritePdo()
                ->where('user_id', $evidence->userId->toString())
                ->where('delivery_id', $evidence->activationDeliveryId->toString())->where('bootstrap', true)->exists()
            || $this->connection->table('access_bootstrap_installation')->where('singleton', true)->whereNull('user_id')->update([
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
