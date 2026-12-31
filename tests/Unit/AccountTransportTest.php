<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Illuminate\Config\Repository;
use Illuminate\Http\Request;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AccountTransportTest extends TestCase
{
    private const string ORIGIN = 'https://workspace.example.test';

    private const string NONCE = '__Secure-fight_laravel_csrf';

    private DateTimeImmutable $now;

    private Repository $config;

    private AccountTransport $transport;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-10-24T12:00:00+00:00');
        $clock = self::createStub(Clock::class);
        $clock->method('now')->willReturnCallback(fn (): DateTimeImmutable => $this->now);
        $this->config = new Repository(['app' => ['url' => self::ORIGIN], 'fight' => ['security' => ['csrf' => bin2hex(random_bytes(32))]]]);
        $this->transport = new AccountTransport($this->config, $clock);
    }

    public function test_a_repeat_bootstrap_does_not_replace_an_existing_browser_nonce(): void
    {
        [$proof, $cookie] = $this->transport->bootstrap(Request::create(self::ORIGIN.'/api/v1/auth/csrf'));
        self::assertSame(self::NONCE, $cookie->getName());
        self::assertSame('/api/v1/auth', $cookie->getPath());
        self::assertSame('strict', $cookie->getSameSite());
        self::assertTrue($cookie->isSecure() && $cookie->isHttpOnly());
        self::assertNull($cookie->getDomain());
        $request = Request::create(self::ORIGIN.'/api/v1/auth/csrf');
        $request->headers->set('Cookie', self::NONCE.'='.$cookie->getValue());

        self::assertSame([$proof, null], $this->transport->bootstrap($request));
    }

    #[TestWith(['Origin', null])]
    #[TestWith(['Origin', 'https://other.example.test'])]
    #[TestWith(['Host', 'other.example.test'])]
    #[TestWith(['Sec-Fetch-Site', 'same-site'])]
    #[TestWith(['Sec-Fetch-Mode', 'navigate'])]
    #[TestWith(['Sec-Fetch-Dest', 'iframe'])]
    #[TestWith(['Sec-Fetch-User', '?1'])]
    #[TestWith(['Forwarded', 'proto=https'])]
    #[TestWith(['X-HTTP-Method-Override', 'POST'])]
    #[TestWith(['Content-Encoding', 'gzip'])]
    #[TestWith(['Content-Type', 'text/plain'])]
    #[TestWith(['Authorization', 'Bearer unused'])]
    #[TestWith(['X-CSRF-Proof', null])]
    #[TestWith(['X-CSRF-Proof', '2010000000.'.'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'])]
    #[TestWith(['Cookie', null])]
    #[TestWith(['Cookie', 'irrelevant=unused'])]
    #[TestWith(['Cookie', self::NONCE.'='.self::NONCE])]
    #[TestWith(['Cookie', [self::NONCE.'=unused', self::NONCE.'=unused']])]
    public function test_cookie_admission_requires_origin_and_a_single_nonce_bound_proof(string $name, string|array|null $value): void
    {
        $request = $this->mutation('{}');
        $request->headers->set($name, $value);

        $this->expectException(PermissionDenied::class);
        $this->transport->object($request);
    }

    public function test_the_proof_expires_without_extending_the_nonce(): void
    {
        $request = $this->mutation('{}');
        $this->now = $this->now->modify('+15 minutes');

        $this->expectException(PermissionDenied::class);
        $this->transport->object($request);
    }

    public function test_a_proof_from_another_browser_nonce_cannot_authorize_a_mutation(): void
    {
        $request = $this->mutation('{}');
        $request->headers->set('Cookie', self::NONCE.'='.bin2hex(random_bytes(32)));

        $this->expectException(PermissionDenied::class);
        $this->transport->object($request);
    }

    #[TestWith(['[]'])]
    #[TestWith(['{"one":"value","\u006fne":"duplicate"}'])]
    #[TestWith(['{"field":'])]
    #[TestWith(['long'])]
    public function test_only_a_bounded_json_object_with_unique_fields_is_accepted(string $body): void
    {
        $request = $this->mutation($body === 'long' ? str_repeat(' ', 8193) : $body);

        $this->expectException(InvalidInput::class);
        $this->transport->object($request);
    }

    public function test_mutation_decodes_the_object_and_reads_the_scoped_refresh_cookie(): void
    {
        $request = $this->mutation('{"remember":true}');
        $credential = str_repeat('ab', 32);
        self::assertNull($this->transport->credential($request));
        $request->headers->set('Cookie', $request->headers->get('Cookie').'; __Secure-fight_laravel_refresh='.$credential);

        self::assertSame(['remember' => true], get_object_vars($this->transport->object($request)));
        self::assertSame($credential, $this->transport->credential($request));
    }

    public function test_read_bootstrap_does_not_accept_a_body(): void
    {
        $this->expectException(InvalidInput::class);
        $this->transport->bootstrap(Request::create(self::ORIGIN.'/api/v1/auth/csrf', content: 'unexpected'));
    }

    public function test_configuration_fails_closed_without_canonical_https(): void
    {
        $this->config->set('app.url', self::ORIGIN.'/');
        $this->expectException(LogicException::class);
        new AccountTransport($this->config, self::createStub(Clock::class));
    }

    public function test_csrf_key_is_not_the_access_signing_key(): void
    {
        $this->config->set('fight.security.access.active', $this->config->get('fight.security.csrf'));
        $this->expectException(LogicException::class);
        new AccountTransport($this->config, self::createStub(Clock::class));
    }

    private function mutation(string $body): Request
    {
        [$data, $cookie] = $this->transport->bootstrap(Request::create(self::ORIGIN.'/api/v1/auth/csrf'));
        $request = Request::create(self::ORIGIN.'/api/v1/auth/refresh', 'POST', content: $body);
        $request->headers->set('Cookie', self::NONCE.'='.$cookie->getValue());
        $request->headers->set('Origin', self::ORIGIN);
        $request->headers->set('Content-Type', 'application/json');
        $request->headers->set('X-CSRF-Proof', $data['proof']);

        return $request;
    }
}
