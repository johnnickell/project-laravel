<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth;

use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

final readonly class RefreshResponder
{
    public function __construct(private SessionResponse $session)
    {
    }

    public function respond(#[SensitiveParameter] TokenSet $tokens): JsonResponse
    {
        return $this->session->issue($tokens, false);
    }

    public function terminal(Request $request, AuthenticationRequired $failure): Response
    {
        return $this->session->retire($request, $failure);
    }
}
