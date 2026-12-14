<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Input\Api\V1\Auth\AccountInput;
use App\Adapter\Http\Responder\Api\V1\Auth\LogoutResponder;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class LogoutAction
{
    public function __construct(
        private AccountTransport $transport,
        private AccountInput $input,
        private AccountAttempts $attempts,
        private SessionLifecycle $sessions,
        private LogoutResponder $responder
    ) {
    }

    public function handle(#[SensitiveParameter] Request $request): Response
    {
        $this->input->noFields($this->transport->object($request));
        $this->attempts->check($request, 'logout', 60);
        $credential = $this->transport->credential($request);
        try {
            if ($credential !== null) {
                $this->sessions->logout($credential, AnonymousId::generate());
            }
        } catch (AuthenticationRequired) {
            // An absent or terminal session is indistinguishable from an admitted logout.
        } catch (Throwable $failure) {
            return $this->responder->respond($request, $failure);
        }

        return $this->responder->respond($request);
    }
}
