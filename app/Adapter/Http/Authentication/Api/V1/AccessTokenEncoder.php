<?php

declare(strict_types=1);

namespace App\Adapter\Http\Authentication\Api\V1;

use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Application\Auth\Security\TokenEncoder;

/**
 * Issues browser access JWTs with the same fixed settings used to verify them.
 */
final readonly class AccessTokenEncoder implements TokenEncoder
{
    public function __construct(private AccessTokenSettings $settings, private Clock $clock)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function encode(array $claims, DateTimeImmutable $expiration): string
    {
        [$issuer, $audience, $active] = $this->settings->at($this->clock->now()->getTimestamp());

        // Common's JWT formatter preserves fractions unless expiration is pinned to a whole second.
        $expiresAtSecond = new DateTimeImmutable('@'.$expiration->getTimestamp());

        return new JwtEncoder($active, 'HS256')->encode(array_replace($claims, ['iss' => $issuer, 'aud' => $audience]), $expiresAtSecond);
    }
}
