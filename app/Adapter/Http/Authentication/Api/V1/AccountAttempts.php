<?php

declare(strict_types=1);

namespace App\Adapter\Http\Authentication\Api\V1;

use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Uses the configured shared Laravel cache for bounded account attempts.
 */
final readonly class AccountAttempts implements LoginThrottle
{
    private const int SECONDS = 900;

    public function __construct(private RateLimiter $limiter)
    {
    }

    public function allows(EmailAddress $email): bool
    {
        return $this->limiter->hit('account:email:'.hash('sha256', $email->canonical()), self::SECONDS) <= 10;
    }

    public function check(Request $request, string $operation, int $limit): void
    {
        $key = 'account:'.$operation.':'.hash('sha256', (string) $request->ip());
        if ($this->limiter->hit($key, self::SECONDS) > $limit) {
            throw new TooManyRequestsHttpException((string) max(1, $this->limiter->availableIn($key)));
        }
    }
}
