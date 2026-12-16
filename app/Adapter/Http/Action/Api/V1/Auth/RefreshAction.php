<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Input\Api\V1\Auth\AccountInput;
use App\Adapter\Http\Responder\Api\V1\Auth\RefreshResponder;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

final readonly class RefreshAction
{
    public function __construct(
        private AccountTransport $transport,
        private AccountInput $input,
        private AccountAttempts $attempts,
        private SessionLifecycle $sessions,
        private RefreshResponder $responder
    ) {
    }

    public function handle(#[SensitiveParameter] Request $request): Response
    {
        $this->input->noFields($this->transport->object($request));
        $this->attempts->check($request, 'refresh', 90);
        $credential = $this->transport->credential($request);
        try {
            if ($credential === null) {
                throw new AuthenticationRequired();
            }
            $tokens = $this->sessions->refresh($credential, AnonymousId::generate())->getTokenSet();
        } catch (AuthenticationRequired $failure) {
            return $this->responder->terminal($request, $failure);
        }

        return $this->responder->respond($tokens ?? throw new StateConflict());
    }
}
