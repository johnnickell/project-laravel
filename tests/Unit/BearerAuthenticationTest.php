<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Authentication\Api\V1\AccessTokenEncoder;
use App\Adapter\Http\Authentication\Api\V1\AccessTokenSettings;
use App\Adapter\Http\Authentication\Api\V1\BearerAuthentication;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Illuminate\Config\Repository;
use Illuminate\Http\Request;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class BearerAuthenticationTest extends TestCase
{
    private const int NOW = 1792843200;

    private string $active;

    private string $previous;

    private Repository $config;

    private UserId $user;

    private RefreshSessionId $session;

    protected function setUp(): void
    {
        $this->active = bin2hex(random_bytes(32));
        $this->previous = bin2hex(random_bytes(32));
        $this->user = UserId::generate();
        $this->session = RefreshSessionId::generate();
        $this->config = new Repository();
        $this->config->set('fight.security.access', [
            'active'   => $this->active,
            'issuer'   => 'https://issuer.example.test',
            'audience' => 'admin-api'
        ]);
    }

    #[TestWith([[]])]
    #[TestWith([['Bearer first.token.value', 'Bearer second.token.value']])]
    #[TestWith([['Bearer  compact.token.value']])]
    public function test_only_one_unambiguous_authorization_header_is_accepted(array $headers): void
    {
        $request = Request::create('/');
        $request->headers->set('Authorization', $headers);
        $this->expectException(AuthenticationRequired::class);
        new BearerAuthentication($request, $this->config, self::createStub(Clock::class))->getAuthenticationContext();
    }

    public function test_verified_access_claims_construct_only_package_identity(): void
    {
        $context = $this->authentication($this->token())->getAuthenticationContext();

        self::assertEquals($this->user, $context->getUserId());
        self::assertEquals($this->session, $context->getRefreshSessionId());
        self::assertSame(3, $context->getAuthenticationVersion());
    }

    public function test_issuer_keeps_integer_claims_when_the_wall_clock_has_microseconds(): void
    {
        $clock = self::createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@'.self::NOW.'.234567'));
        $token = new AccessTokenEncoder(new AccessTokenSettings($this->config), $clock)->encode([
            'sub'          => $this->user->toString(),
            'sid'          => $this->session->toString(),
            'iat'          => self::NOW,
            'type'         => 'access',
            'auth_version' => 3
        ], new DateTimeImmutable('@'.(self::NOW + 900).'.234567'));

        self::assertEquals($this->user, $this->authentication($token)->getAuthenticationContext()->getUserId());
    }

    public function test_previous_key_stops_at_the_issuance_cutoff_and_old_tokens_keep_their_original_lifetime(): void
    {
        $this->rotate(self::NOW - 1);
        self::assertEquals($this->user, $this->authentication($this->token(
            ['iat' => self::NOW - 1],
            self::NOW + 899,
            $this->previous
        ))->getAuthenticationContext()->getUserId());

        $this->expectException(AuthenticationRequired::class);
        $this->authentication($this->token(key: $this->previous))->getAuthenticationContext();
    }

    public function test_tampered_signature_is_denied_even_during_rotation(): void
    {
        $this->rotate(self::NOW);
        $this->expectException(AuthenticationRequired::class);
        $this->authentication($this->token(key: bin2hex(random_bytes(32))))->getAuthenticationContext();
    }

    public function test_previous_key_has_no_authority_when_its_window_ends(): void
    {
        $this->rotate(self::NOW - 900);
        $this->expectException(AuthenticationRequired::class);
        $this->authentication($this->token(key: $this->previous))->getAuthenticationContext();
    }

    #[TestWith([['type' => 'refresh']])]
    #[TestWith([['iss' => 'https://different.example.test']])]
    #[TestWith([['aud' => 'different']])]
    #[TestWith([['iat' => self::NOW + 1], self::NOW + 901])]
    #[TestWith([['iat' => self::NOW - 900], self::NOW])]
    #[TestWith([[], self::NOW + 901])]
    #[TestWith([['nbf' => self::NOW + 1]])]
    #[TestWith([['auth_version' => '3']])]
    #[TestWith([['sid' => 'not-a-session']])]
    public function test_signed_claims_that_are_not_current_access_identity_are_denied(array $claims, int $exp = self::NOW + 900): void
    {
        $this->expectException(AuthenticationRequired::class);
        $this->authentication($this->token($claims, $exp))->getAuthenticationContext();
    }

    public function test_algorithm_does_not_follow_the_token_header(): void
    {
        $this->expectException(AuthenticationRequired::class);
        $this->authentication($this->token(key: $this->active.$this->active, algorithm: 'HS384'))->getAuthenticationContext();
    }

    #[TestWith(['issuer', 'http://issuer.example.test'])]
    #[TestWith(['issuer', 'https://issuer.example.test?a=b'])]
    #[TestWith(['active', 'not-a-key'])]
    #[TestWith(['active', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'])]
    #[TestWith(['last_issued_at', self::NOW + 1])]
    public function test_invalid_verification_configuration_is_not_an_authentication_refusal(string $name, string|int $value): void
    {
        $this->rotate(self::NOW);
        $this->config->set('fight.security.access.'.$name, $value);
        $this->expectException(LogicException::class);
        $this->authentication($this->token())->getAuthenticationContext();
    }

    private function rotate(int $cutoff): void
    {
        $this->config->set('fight.security.access.previous', $this->previous);
        $this->config->set('fight.security.access.last_issued_at', (string) $cutoff);
    }

    private function token(array $override = [], int $exp = self::NOW + 900, ?string $key = null, string $algorithm = 'HS256'): string
    {
        return new JwtEncoder($key ?? $this->active, $algorithm)->encode($override + [
            'iss'          => 'https://issuer.example.test',
            'aud'          => 'admin-api',
            'sub'          => $this->user->toString(),
            'sid'          => $this->session->toString(),
            'iat'          => self::NOW,
            'type'         => 'access',
            'auth_version' => 3
        ], new DateTimeImmutable('@'.$exp));
    }

    private function authentication(string $token): BearerAuthentication
    {
        $request = Request::create('/');
        $request->headers->set('Authorization', 'Bearer '.$token);
        $clock = self::createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@'.self::NOW));

        return new BearerAuthentication($request, $this->config, $clock);
    }
}
