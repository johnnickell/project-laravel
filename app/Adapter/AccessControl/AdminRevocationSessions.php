<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Domain\Repository\Pagination;
use LogicException;

/** @internal Repository view for the real revoke handler's transaction. */
final readonly class AdminRevocationSessions implements RefreshSessionRepository
{
    public function __construct(private RefreshSessionRepository $sessions, private UserId $actor)
    {
    }

    public function getById(RefreshSessionId $id): ?RefreshSession
    {
        $session = $this->sessions->getById($id);
        // The package skips the admin port for self-service. Guard the same read, not a preflight lookup.
        if ($session !== null && $session->getId()->equals($id) && $session->getUserId()->equals($this->actor)) {
            throw new PermissionDenied('Session administration rejected.');
        }

        return $session;
    }

    public function replace(RefreshSession $expected, RefreshSession $replacement): bool
    {
        return $this->sessions->replace($expected, $replacement);
    }

    public function getByUserId(UserId $userId, DateTimeImmutable $at, Pagination $pagination): never
    {
        throw new LogicException('Unsupported operation in admin revocation.');
    }

    public function getAllActiveByUserId(UserId $userId, DateTimeImmutable $at): never
    {
        throw new LogicException('Unsupported operation in admin revocation.');
    }

    public function getByCredential(RefreshCredential $refreshCredential): never
    {
        throw new LogicException('Unsupported operation in admin revocation.');
    }

    public function getByUsedCredential(RefreshCredential $refreshCredential): never
    {
        throw new LogicException('Unsupported operation in admin revocation.');
    }
}
