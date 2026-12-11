<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Api\V1\Users\Sessions;

use Closure;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionRevocationReasonException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates the DELETE Action's sole body field before handle() runs
 */
final class ValidateRevocationReason
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $raw = $request->getContent();
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));
        // Match exactly one JSON string member, before JSON decoding could collapse duplicate names.
        $string = '"(?:[^"\\\\]++|\\\\.)*"';
        if (
            $type !== 'application/json' || strlen($raw) > 8192
            || preg_match('~\A[ \t\r\n]*\{[ \t\r\n]*'.$string.'[ \t\r\n]*:[ \t\r\n]*'.$string.'[ \t\r\n]*\}[ \t\r\n]*\z~s', $raw) !== 1
            || $request->server->get('QUERY_STRING', '') !== ''
        ) {
            throw new InvalidInput();
        }
        $reason = json_decode($raw, true)['reason'] ?? null;
        $private = <<<'PATTERN'
            ~ [\p{Cc}\p{Cf}] | password | token | credential | secret | authorization | bearer | ciphertext
            | \b[a-z][a-z0-9+.-]*:// | \bwww\. | \b[0-9a-f]{32,}\b
            | \beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+ ~iux
            PATTERN;
        if (! is_string($reason) || mb_strlen($reason, 'UTF-8') > 500 || preg_match($private, $reason) !== 0) {
            throw new InvalidInput();
        }

        try {
            $request->attributes->set(SessionRevocationReason::class, SessionRevocationReason::fromString($reason));
        } catch (SessionRevocationReasonException) {
            throw new InvalidInput();
        }

        try {
            return $next($request);
        } finally {
            $request->attributes->remove(SessionRevocationReason::class);
        }
    }
}
