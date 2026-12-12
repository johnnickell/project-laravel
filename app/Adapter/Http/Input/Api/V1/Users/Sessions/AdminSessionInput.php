<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Api\V1\Users\Sessions;

use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionRevocationReasonException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Repository\Pagination;

/**
 * Maps checked route and query input after Permission admission
 */
final class AdminSessionInput
{
    public static function user(string $value): UserId
    {
        try {
            return UserId::fromString($value);
        } catch (DomainException) {
            throw new InvalidInput();
        }
    }

    public static function session(string $value): RefreshSessionId
    {
        try {
            return RefreshSessionId::fromString($value);
        } catch (DomainException) {
            throw new InvalidInput();
        }
    }

    public static function pagination(ApplicationData $input): Pagination
    {
        /** @var string $page */
        $page = $input->get('page', '1');
        /** @var string $perPage */
        $perPage = $input->get('per_page', '25');

        return Pagination::strict((int) $page, (int) $perPage);
    }

    public static function reason(string $value): SessionRevocationReason
    {
        // HTTP audit text must not include credentials, links, or control characters.
        $private = <<<'PATTERN'
            ~ [\p{Cc}\p{Cf}] | password | token | credential | secret | authorization | bearer | ciphertext
            | \b[a-z][a-z0-9+.-]*:// | \bwww\. | \b[0-9a-f]{32,}\b
            | \beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+ ~iux
            PATTERN;
        if (preg_match($private, $value) !== 0) {
            throw new InvalidInput();
        }

        try {
            return SessionRevocationReason::fromString($value);
        } catch (SessionRevocationReasonException) {
            throw new InvalidInput();
        }
    }
}
