<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth;

use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * The published client requires the literal no-store value, without Symfony's appended private.
 */
final class AccountResponseHeaders extends ResponseHeaderBag
{
    public static function from(ResponseHeaderBag $original): self
    {
        $headers = new self($original->allPreserveCaseWithoutCookies());
        foreach ($original->getCookies() as $cookie) {
            $headers->setCookie($cookie);
        }
        $headers->set('Cache-Control', 'no-store');

        return $headers;
    }

    protected function computeCacheControlValue(): string
    {
        return 'no-store';
    }
}
