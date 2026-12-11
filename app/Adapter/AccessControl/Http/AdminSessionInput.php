<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl\Http;

use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Repository\Pagination;
use Illuminate\Http\Request;
use LogicException;

/**
 * Maps checked route and query input after Permission admission
 */
final class AdminSessionInput
{
    public static function admitted(Request $request): SecurityContext
    {
        $context = $request->attributes->get(SecurityContext::class);
        if (! $context instanceof SecurityContext) {
            throw new LogicException('The route has no admitted User operation.');
        }

        return $context;
    }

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

    public static function pagination(Request $request): Pagination
    {
        // PHP's parsed query bag collapses repeated keys; check the original query instead.
        $raw = (string) $request->server->get('QUERY_STRING', '');
        $values = [];
        foreach ($raw === '' ? [] : explode('&', $raw) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            $value = urldecode($value);
            $max = match ($key) {
                'page' => 1000,
                'per_page' => 100,
                default => throw new InvalidInput(),
            };
            if (isset($values[$key]) || preg_match('/\A[1-9][0-9]{0,3}\z/', $value) !== 1 || (int) $value > $max) {
                throw new InvalidInput();
            }
            $values[$key] = (int) $value;
        }

        return Pagination::strict($values['page'] ?? 1, $values['per_page'] ?? 25);
    }
}
