<?php

declare(strict_types=1);

namespace App\Adapter\Http\Authentication\Api\V1;

use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContext;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Application\Auth\Exception\TokenException;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Domain\Exception\DomainException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;

/**
 * Verifies bearer identity only; the shared principal resolver selects live grants
 */
final readonly class BearerAuthentication implements AuthenticationContextProvider
{
    public function __construct(private Request $request, private Repository $config, private Clock $clock)
    {
    }

    public function getAuthenticationContext(): AuthenticationContext
    {
        $headers = $this->request->headers->all('Authorization');
        if (
            count($headers) !== 1 || strlen($headers[0]) > 2055 || preg_match(
                '/\ABearer ([A-Za-z0-9_-]+\.([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]+)\z/i',
                $headers[0],
                $parts
            ) !== 1
        ) {
            throw new AuthenticationRequired();
        }

        $now = $this->clock->now()->getTimestamp();
        [$issuer, $audience, $active, $previous, $retired] = new AccessTokenSettings($this->config)->at($now);

        $verifiedWithPrevious = false;
        try {
            new JwtDecoder($active, 'HS256')->decode($parts[1]);
        } catch (TokenException) {
            if ($previous === null || $retired === null || $now >= $retired + AccessTokenSettings::LIFETIME) {
                throw new AuthenticationRequired();
            }
            try {
                new JwtDecoder($previous, 'HS256')->decode($parts[1]);
                $verifiedWithPrevious = true;
            } catch (TokenException) {
                throw new AuthenticationRequired();
            }
        }

        // Read signed JSON without the decoder's date and audience coercions.
        $claims = json_decode((string) base64_decode(strtr($parts[2], '-_', '+/'), true), true);
        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        $version = $claims['auth_version'] ?? null;
        $user = $claims['sub'] ?? null;
        $session = $claims['sid'] ?? null;
        if (
            ($claims['type'] ?? null) !== 'access' || ($claims['iss'] ?? null) !== $issuer
            || ! in_array($claims['aud'] ?? null, [$audience, [$audience]], true) || ! is_int($iat) || ! is_int($exp)
            || $iat < 1 || $iat > $now || $exp <= $now || $exp - $iat !== AccessTokenSettings::LIFETIME
            || (array_key_exists('nbf', $claims) && $claims['nbf'] !== $iat)
            || ($verifiedWithPrevious && $iat > $retired)
            || ! is_int($version) || $version < 1 || ! is_string($user) || ! is_string($session)
        ) {
            throw new AuthenticationRequired();
        }

        try {
            return new AuthenticationContext(UserId::fromString($user), RefreshSessionId::fromString($session), $version);
        } catch (DomainException) {
            throw new AuthenticationRequired();
        }
    }
}
