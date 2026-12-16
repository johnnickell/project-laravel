<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Responder\Api\V1\Auth\CsrfBootstrapResponder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class CsrfBootstrapAction
{
    public function __construct(private AccountTransport $transport, private AccountAttempts $attempts, private CsrfBootstrapResponder $responder)
    {
    }

    public function handle(Request $request): JsonResponse
    {
        $this->attempts->check($request, 'csrf', 120);
        [$proof, $nonce] = $this->transport->bootstrap($request);

        return $this->responder->respond($proof, $nonce);
    }
}
