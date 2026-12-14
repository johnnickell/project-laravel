<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Input\Api\V1\Auth\AccountInput;
use App\Adapter\Http\Responder\Api\V1\Auth\LoginResponder;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SensitiveParameter;

final readonly class LoginAction
{
    public function __construct(
        private AccountTransport $transport,
        private AccountInput $input,
        private AccountAttempts $attempts,
        private UserAuthentication $authentication,
        private LoginResponder $responder
    ) {
    }

    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        $fields = $this->transport->object($request);
        $this->attempts->check($request, 'login', 30);
        [$email, $password, $remember] = $this->input->login($fields);

        return $this->responder->respond($this->authentication->login($email, $password, $remember));
    }
}
