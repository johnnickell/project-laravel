<?php

declare(strict_types=1);

namespace App\Adapter\Http\Authentication\Api\V1;

use Illuminate\Contracts\Config\Repository;
use LogicException;
use SensitiveParameter;

/**
 * Validated configuration shared by issuance and verification.
 */
final readonly class AccessTokenSettings
{
    public const int LIFETIME = 900;

    public function __construct(private Repository $config)
    {
    }

    public static function key(#[SensitiveParameter] mixed $key): string
    {
        if (
            ! is_string($key) || preg_match('/\A(?:[0-9a-f]{2}){32,64}\z/', $key) !== 1
            || strlen(count_chars((string) hex2bin($key), 3)) < 16
        ) {
            throw new LogicException('Invalid account key configuration.');
        }

        return $key;
    }

    /** @return array{string, string, string, ?string, ?int} */
    public function at(int $now): array
    {
        $issuer = $this->config->get('fight.security.access.issuer');
        $audience = $this->config->get('fight.security.access.audience');
        $active = $this->config->get('fight.security.access.active');
        $previous = $this->config->get('fight.security.access.previous');
        $retired = $this->config->get('fight.security.access.last_issued_at');
        if (
            ! is_string($issuer) || strlen($issuer) > 256 || ! str_starts_with($issuer, 'https://')
            || ! filter_var($issuer, FILTER_VALIDATE_URL) || strpbrk($issuer, '?#') !== false
            || parse_url($issuer, PHP_URL_USER) !== null
            || ! is_string($audience) || preg_match('~\A[A-Za-z0-9][A-Za-z0-9:._/\-]{0,255}\z~', $audience) !== 1
        ) {
            throw new LogicException('Invalid bearer issuer or audience configuration.');
        }
        $active = self::key($active);
        if ($previous !== null || $retired !== null) {
            $previous = self::key($previous);
            $retired = filter_var($retired, FILTER_VALIDATE_INT);
            if ($retired === false || $retired < 1 || $retired > $now || $previous === $active) {
                throw new LogicException('Invalid bearer rotation configuration.');
            }
        }

        return [$issuer, $audience, $active, $previous, $retired];
    }
}
