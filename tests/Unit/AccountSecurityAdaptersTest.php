<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Authentication\Api\V1\AccessTokenEncoder;
use App\Adapter\Http\Authentication\Api\V1\AccessTokenSettings;
use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\RandomRefreshCredential;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class AccountSecurityAdaptersTest extends TestCase
{
    public function test_access_token_uses_configured_claims_and_whole_second_expiry(): void
    {
        $clock = self::createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@1800000000.234567'));
        $settings = new AccessTokenSettings(new Config([
            'fight.security.access.issuer'   => 'https://workspace.example.test',
            'fight.security.access.audience' => 'workspace-client',
            'fight.security.access.active'   => bin2hex(random_bytes(32))
        ]));

        $token = new AccessTokenEncoder($settings, $clock)->encode(
            ['sub' => 'fixture-user', 'iss' => 'ignored', 'aud' => 'ignored'],
            new DateTimeImmutable('@1800000900.234567')
        );

        [, $payload] = explode('.', $token);
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('fixture-user', $claims['sub']);
        self::assertSame('https://workspace.example.test', $claims['iss']);
        self::assertSame('workspace-client', $claims['aud']);
        self::assertSame(1800000900, $claims['exp']);
    }

    public function test_email_budget_applies_to_an_account_and_not_to_another_account(): void
    {
        $attempts = new AccountAttempts(new RateLimiter(new Repository(new ArrayStore())));
        $email = EmailAddress::fromString('member@example.test');
        for ($attempt = 0; $attempt < 10; $attempt++) {
            self::assertTrue($attempts->allows($email));
        }

        self::assertFalse($attempts->allows($email));
        self::assertTrue($attempts->allows(EmailAddress::fromString('other@example.test')));
    }

    public function test_request_budget_reports_a_retry_after_and_is_separate_for_each_operation(): void
    {
        $attempts = new AccountAttempts(new RateLimiter(new Repository(new ArrayStore())));
        $request = Request::create('/', server: ['REMOTE_ADDR' => '192.0.2.1']);
        $attempts->check($request, 'login', 1);
        $attempts->check($request, 'refresh', 1);

        try {
            $attempts->check($request, 'login', 1);
            self::fail('An exhausted request budget should be throttled.');
        } catch (TooManyRequestsHttpException $failure) {
            self::assertSame(429, $failure->getStatusCode());
            self::assertGreaterThan(0, (int) $failure->getHeaders()['Retry-After']);
        }
    }

    public function test_refresh_generator_returns_a_new_wire_credential_for_each_call(): void
    {
        $generator = new RandomRefreshCredential();
        $first = $generator->generate()->toString();
        $second = $generator->generate()->toString();

        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $first);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $second);
        self::assertNotSame($first, $second);
    }
}
