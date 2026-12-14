<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Validations;

use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Responder\Api\V1\Validations\AccountFormResponder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class AccountFormAction
{
    public function __construct(private AccountTransport $transport, private AccountFormResponder $responder)
    {
    }

    public function handle(Request $request, string $form): JsonResponse
    {
        $this->transport->assertRead($request);

        return $this->responder->respond($form);
    }
}
