<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository;

use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Illuminate\Database\Connection;
use JsonException;
use LogicException;
use PDOException;
use RuntimeException;
use SensitiveParameter;

final readonly class PostgresAuditEvidenceRepository implements AuditEvidenceRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function add(#[SensitiveParameter] AuditEvidence $evidence): void
    {
        if ($this->connection->transactionLevel() === 0) {
            throw new LogicException('Restricted audit requires the owning transaction.');
        }

        try {
            // Use the transaction's PDO directly: Laravel query listeners and QueryException can expose bindings.
            $insert = $this->connection->getPdo()->prepare('insert into access_restricted_audit (id, evidence) values (?, ?)');
            if ($insert !== false && $insert->execute([$evidence->getId()->toString(), json_encode($evidence->toArray(), JSON_THROW_ON_ERROR)])) {
                return;
            }
        } catch (PDOException | JsonException) {
            // A PostgreSQL error can include row contents. Do not retain it as a public exception cause.
        }

        throw new RuntimeException('Restricted audit could not be recorded.');
    }
}
