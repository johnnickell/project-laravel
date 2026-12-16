<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth;

use App\Adapter\Http\Authentication\Api\V1\AccessTokenSettings;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Shared presentation for credential issuance and cookie retirement.
 */
final readonly class SessionResponse
{
    public function __construct(private AccountTransport $transport, private ExceptionHandler $errors)
    {
    }

    public function issue(#[SensitiveParameter] TokenSet $tokens, bool $newNonce): JsonResponse
    {
        $expires = $tokens->getAccessTokenExpiresAt()->getTimestamp();
        $response = new JsonResponse(['status' => 'success', 'data' => [
            'access_token' => $tokens->getAccessToken()->toString(),
            'issued_at'    => $expires - AccessTokenSettings::LIFETIME,
            'expires_at'   => $expires
        ]]);
        $response->headers->setCookie($this->transport->refresh($tokens));
        if ($newNonce) {
            $response->headers->setCookie($this->transport->newNonce());
        }

        return $response;
    }

    public function retire(Request $request, ?Throwable $failure = null): Response
    {
        $response = $failure === null ? new JsonResponse(['status' => 'success', 'data' => null]) : $this->errors->render($request, $failure);
        foreach ($this->transport->expired() as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }
}
