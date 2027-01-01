<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use App\Adapter\Http\Responder\Api\V1\Auth\LogoutResponder;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\Common\Application\Attribute\Validation;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class LogoutAction
{
    public function __construct(
        private AccountTransport $transport,
        private AccountAttempts $attempts,
        private SessionLifecycle $sessions,
        private LogoutResponder $responder
    ) {
    }

    #[Middleware(ValidateInput::class.':account')]
    #[Validation]
    public function handle(#[SensitiveParameter] Request $request): Response
    {
        $this->attempts->check($request, 'logout', 60);
        $credential = $this->transport->credential($request);
        try {
            if ($credential !== null) {
                $this->sessions->logout($credential, AnonymousId::generate());
            }
        } catch (Throwable $failure) {
            // A refused credential does not prove the session ended.
            return $this->responder->respond($request, $failure);
        }

        return $this->responder->respond($request);
    }
}
