<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Authentication\Api\V1\AccessTokenEncoder;
use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\RandomRefreshCredential;
use App\Adapter\Providers\AccountServiceProvider;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\User\Authentication\TokenIssuer;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

final class AccountServiceProviderTest extends TestCase
{
    public function test_registration_supplies_the_account_lifetimes_to_the_package(): void
    {
        $app = new Application();
        new AccountServiceProvider($app)->register();
        $issued = new DateTimeImmutable('2026-01-01T00:00:00Z');

        $policy = $app->make(AuthenticationTokenPolicy::class);

        self::assertSame('2026-01-01T00:15:00+00:00', $policy->accessExpiresAt($issued)->format(DATE_ATOM));
        self::assertSame('2026-01-02', $policy->refreshIdleExpiresAt($issued, false)->format('Y-m-d'));
        self::assertSame('2026-01-03', $policy->refreshAbsoluteExpiresAt($issued, false)->format('Y-m-d'));
        self::assertSame('2026-01-31', $policy->refreshIdleExpiresAt($issued, true)->format('Y-m-d'));
        self::assertSame('2027-01-01', $policy->refreshAbsoluteExpiresAt($issued, true)->format('Y-m-d'));
        self::assertSame(5, $policy->refreshConflictWindow()->s);
    }

    public function test_registration_selects_browser_credentials_without_resolving_package_use_cases(): void
    {
        $app = new Application();
        new AccountServiceProvider($app)->register();

        self::assertInstanceOf(RandomRefreshCredential::class, $app->make(RefreshCredentialGenerator::class));
        self::assertSame(AccessTokenEncoder::class, $app->contextual[TokenIssuer::class][TokenEncoder::class]);
        self::assertSame(AccountAttempts::class, $app->contextual[UserAuthentication::class][LoginThrottle::class]);
    }

    public function test_password_factories_supply_the_same_algorithm_for_known_and_unknown_accounts(): void
    {
        $app = new Application();
        new AccountServiceProvider($app)->register();
        $bindings = $app->contextual[UserAuthentication::class];
        $hasher = $bindings[PasswordHasher::class]($app);
        $validator = $bindings[PasswordValidator::class]($app);
        $dummy = $bindings[PasswordHash::class]($app);
        $password = 'fixture password';
        $hash = $hasher->hash($password);

        self::assertSame('argon2id', password_get_info($hash)['algoName']);
        self::assertTrue($validator->validate($password, $hash));
        self::assertSame(password_get_info($hash), password_get_info($dummy->toString()));
    }
}
