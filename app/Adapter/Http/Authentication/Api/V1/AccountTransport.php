<?php

declare(strict_types=1);

namespace App\Adapter\Http\Authentication\Api\V1;

use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use JsonException;
use LogicException;
use SensitiveParameter;
use stdClass;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Owns the exact browser transport and scoped cookie identities, not account authority.
 */
final readonly class AccountTransport
{
    private const string NONCE = '__Secure-fight_laravel_csrf';
    private const string REFRESH = '__Secure-fight_laravel_refresh';
    private const int PROOF_LIFETIME = 900;

    private string $origin;
    private string $key;

    public function __construct(Repository $config, private Clock $clock)
    {
        $origin = $config->get('app.url');
        if (
            ! is_string($origin) || preg_match('~\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[1-9][0-9]{0,4})?\z~', $origin) !== 1
            || ! filter_var($origin, FILTER_VALIDATE_URL) || str_ends_with($origin, ':443')
        ) {
            throw new LogicException('Account transport requires an exact HTTPS APP_URL.');
        }
        $this->origin = $origin;
        $this->key = AccessTokenSettings::key($config->get('fight.security.csrf'));
        if (in_array($this->key, [$config->get('fight.security.access.active'), $config->get('fight.security.access.previous')], true)) {
            throw new LogicException('Account transport and access keys must be distinct.');
        }
    }

    public function assertRead(Request $request): void
    {
        $this->assertOrigin($request, 'GET');
        if ($request->headers->has('Content-Type') || fread($request->getContent(true), 1) !== '') {
            throw new InvalidInput();
        }
    }

    /** @return array{array{proof: string, expires_at: int}, ?Cookie} */
    public function bootstrap(Request $request): array
    {
        $this->assertRead($request);
        $nonce = $this->readCookie($request, self::NONCE);
        $cookie = null;
        if ($nonce === null) {
            $cookie = $this->newNonce();
            $nonce = $cookie->getValue();
        }
        $expires = $this->clock->now()->getTimestamp() + self::PROOF_LIFETIME;

        return [['proof' => $expires.'.'.$this->sign($nonce, (string) $expires), 'expires_at' => $expires], $cookie];
    }

    public function object(#[SensitiveParameter] Request $request): stdClass
    {
        $this->assertOrigin($request, 'POST');
        $type = $request->headers->all('Content-Type');
        $proof = $request->headers->all('X-CSRF-Proof');
        $nonce = $this->readCookie($request, self::NONCE);
        $now = $this->clock->now()->getTimestamp();
        if (
            $request->headers->has('Authorization') || count($type) !== 1 || ! is_string($type[0])
            || preg_match('/\Aapplication\/json(?:[ \t]*;[ \t]*charset=utf-8)?\z/i', $type[0]) !== 1
            || $nonce === null || count($proof) !== 1 || ! is_string($proof[0])
            || preg_match('/\A([1-9][0-9]{0,9})\.([a-f0-9]{64})\z/', $proof[0], $parts) !== 1
            || (int) $parts[1] <= $now || (int) $parts[1] > $now + self::PROOF_LIFETIME
            || ! hash_equals($this->sign($nonce, $parts[1]), $parts[2])
        ) {
            throw new PermissionDenied();
        }

        $body = stream_get_contents($request->getContent(true), 8193);
        if ($body === false || strlen($body) > 8192) {
            throw new InvalidInput();
        }
        try {
            $input = json_decode($body, false, 3, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidInput();
        }
        // Count property tokens to refuse duplicates (including escaped spellings).
        if (
            ! $input instanceof stdClass || preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"(\s*:)?~s', $body, $tokens) === false
            || count(array_filter($tokens[1])) !== count(get_object_vars($input))
        ) {
            throw new InvalidInput();
        }

        return $input;
    }

    public function credential(Request $request): ?string
    {
        return $this->readCookie($request, self::REFRESH);
    }

    public function refresh(#[SensitiveParameter] TokenSet $tokens): Cookie
    {
        return self::cookie(
            self::REFRESH,
            $tokens->getRefreshCredential()->toString(),
            $tokens->isRemembered() ? $tokens->getRefreshExpiresAt()->getTimestamp() : 0
        );
    }

    public function newNonce(): Cookie
    {
        return self::cookie(self::NONCE, bin2hex(random_bytes(32)), 0);
    }

    /** @return list<Cookie> */
    public function expired(): array
    {
        return [self::cookie(self::REFRESH, null, 1), self::cookie(self::NONCE, null, 1)];
    }

    private static function cookie(string $name, #[SensitiveParameter] ?string $value, int $expiry): Cookie
    {
        return Cookie::create($name, $value, $expiry, '/api/v1/auth', null, true, true, true, Cookie::SAMESITE_STRICT);
    }

    private function assertOrigin(Request $request, string $method): void
    {
        $origin = $request->headers->all('Origin');
        if (
            $request->getRealMethod() !== $method || $request->getMethod() !== $method
            || $request->getSchemeAndHttpHost() !== $this->origin
            || $request->headers->all('Host') !== [substr($this->origin, 8)]
            || ($method === 'POST' || $origin !== []) && $origin !== [$this->origin]
            || str_contains($request->getRequestUri(), '?')
        ) {
            throw new PermissionDenied();
        }
        foreach (array_keys($request->headers->all()) as $header) {
            if (preg_match('/\A(?:forwarded|x-forwarded-.*|x-original-.*|x-http-method.*|x-method-override|content-encoding|access-control-request-.*|sec-fetch-user)\z/i', $header) === 1) {
                throw new PermissionDenied();
            }
        }
        foreach (['Sec-Fetch-Site' => ['same-origin'], 'Sec-Fetch-Mode' => ['cors', 'same-origin'], 'Sec-Fetch-Dest' => ['empty']] as $name => $values) {
            $headers = $request->headers->all($name);
            if ($headers !== [] && (count($headers) !== 1 || ! in_array($headers[0], $values, true))) {
                throw new PermissionDenied();
            }
        }
    }

    private function readCookie(Request $request, string $name): ?string
    {
        $headers = $request->headers->all('Cookie');
        if ($headers === []) {
            return null;
        }
        if (count($headers) !== 1 || ! is_string($headers[0]) || strlen($headers[0]) > 4096) {
            throw new PermissionDenied();
        }
        $pattern = '~(?:\A|;)[ \t]*'.preg_quote($name, '~').'[ \t]*(?:=([^;]*))?(?=;|\z)~';
        $found = preg_match_all($pattern, $headers[0], $matches);
        if ($found === 0) {
            return null;
        }
        if ($found !== 1 || preg_match('/\A[0-9a-f]{64}\z/', $matches[1][0]) !== 1) {
            throw new PermissionDenied();
        }

        return $matches[1][0];
    }

    private function sign(#[SensitiveParameter] string $nonce, string $expires): string
    {
        return hash_hmac('sha256', 'laravel-account-csrf-v1|'.$this->origin.'|'.$nonce.'|'.$expires, $this->key);
    }
}
