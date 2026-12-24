<?php

declare(strict_types=1);

namespace App\Adapter\Http;

use Closure;
use Illuminate\Http\Request;

final class ManagedPreviewHttps
{
    /** @param Closure(string): (list<string>|false) $resolve */
    public static function apply(Request $request, string $record, Closure $resolve): void
    {
        $identity = json_decode($record, true, 3);
        if (! is_array($identity)) {
            return;
        }

        $host = $identity['host'] ?? null;
        $peer = $identity['relay_ip'] ?? null;
        $alias = $identity['relay_dns'] ?? null;

        // Use only the raw Host and the immediate socket peer, never forwarded headers.
        if (
            is_string($host) && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && $request->headers->all('Host') === [$host]
            && is_string($peer) && filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && $request->server('REMOTE_ADDR') === $peer
            && is_string($alias) && preg_match('/\A[a-f0-9]{12}\z/', $alias) === 1
            && $resolve($alias.'.') === [$peer]
        ) {
            $request->server->set('HTTPS', 'on');
        }
    }
}
