<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth;

use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use Illuminate\Http\JsonResponse;
use SensitiveParameter;

final readonly class ActivateInvitationResponder
{
    public function __construct(private SessionResponse $session)
    {
    }

    public function respond(#[SensitiveParameter] TokenSet $tokens): JsonResponse
    {
        return $this->session->issue($tokens, true);
    }
}
