<?php

declare(strict_types=1);

namespace App\Adapter\Providers;

use App\Adapter\Http\Authentication\Api\V1\AccessTokenEncoder;
use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\RandomRefreshCredential;
use DateInterval;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\User\Authentication\TokenIssuer;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\Common\Adapter\Auth\Security\PhpPasswordHasher;
use Fight\Common\Adapter\Auth\Security\PhpPasswordValidator;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Illuminate\Support\ServiceProvider;

/**
 * Selects the published synchronous account services and native Laravel dependencies.
 */
final class AccountServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AuthenticationTokenPolicy::class, static fn (): AuthenticationTokenPolicy => new AuthenticationTokenPolicy(
            new DateInterval('PT15M'),
            new DateInterval('P1D'),
            new DateInterval('P2D'),
            new DateInterval('P30D'),
            new DateInterval('P1Y'),
            new DateInterval('PT5S')
        ));
        $this->app->bind(RefreshCredentialGenerator::class, RandomRefreshCredential::class);
        $this->app->when(TokenIssuer::class)->needs(TokenEncoder::class)->give(AccessTokenEncoder::class);
        $this->app->when(UserAuthentication::class)->needs(LoginThrottle::class)->give(AccountAttempts::class);
        $this->app->when(UserAuthentication::class)->needs(PasswordHasher::class)
            ->give(static fn (): PasswordHasher => new PhpPasswordHasher(PASSWORD_ARGON2ID));
        $this->app->when(UserAuthentication::class)->needs(PasswordValidator::class)
            ->give(static fn (): PasswordValidator => new PhpPasswordValidator(PASSWORD_ARGON2ID));
        // An Argon2id hash of a discarded random value equalizes unknown-account verification costs.
        $this->app->when(UserAuthentication::class)->needs(PasswordHash::class)->give(static fn (): PasswordHash => PasswordHash::fromString(
            '$argon2id$v=19$m=65536,t=4,p=1$Ung3REtKSzNnM1B6UnNETw$LtWVOycK7w8/582TCf/y1SSFEx6g+dlDXEKr+xIMh+w'
        ));
    }
}
