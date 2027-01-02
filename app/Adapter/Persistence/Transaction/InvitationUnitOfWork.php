<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Transaction;

use Fight\Common\Adapter\Persistence\Laravel\LaravelTransactionalUnitOfWork;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Throwable;

final readonly class InvitationUnitOfWork implements TransactionalUnitOfWork
{
    public function __construct(private LaravelTransactionalUnitOfWork $transaction)
    {
    }

    public function commitTransactional(callable $operation): mixed
    {
        $started = false;
        $operationFailure = null;
        try {
            return $this->transaction->commitTransactional(static function () use ($operation, &$started, &$operationFailure): mixed {
                $started = true;
                try {
                    return $operation();
                } catch (Throwable $failure) {
                    $operationFailure = $failure;
                    throw $failure;
                }
            });
        } catch (Throwable $failure) {
            // Laravel rethrows the callback failure after a successful rollback, not a commit error.
            /** @var Throwable|null $operationFailure Set by the transaction callback. */
            throw $started && $failure !== $operationFailure ? new InvitationCommitUnconfirmed(
                'Invitation transaction outcome is unconfirmed.',
                previous: $failure
            ) : $failure;
        }
    }

    public function isClosed(): bool
    {
        return $this->transaction->isClosed();
    }
}
