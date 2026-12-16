<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class LogoutResponder
{
    public function __construct(private SessionResponse $session)
    {
    }

    public function respond(Request $request, ?Throwable $failure = null): Response
    {
        return $this->session->retire($request, $failure);
    }
}
