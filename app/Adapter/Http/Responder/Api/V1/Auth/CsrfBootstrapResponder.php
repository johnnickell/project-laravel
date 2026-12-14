<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth;

use Illuminate\Http\JsonResponse;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;

final class CsrfBootstrapResponder
{
    /** @param array{proof: string, expires_at: int} $proof */
    public function respond(#[SensitiveParameter] array $proof, #[SensitiveParameter] ?Cookie $nonce): JsonResponse
    {
        $response = new JsonResponse(['status' => 'success', 'data' => $proof]);
        if ($nonce !== null) {
            $response->headers->setCookie($nonce);
        }

        return $response;
    }
}
