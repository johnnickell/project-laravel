<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Input\Api\V1\Auth\AccountInput;
use App\Adapter\Http\Responder\Api\V1\Auth\ActivateInvitationResponder;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SensitiveParameter;

final readonly class ActivateInvitationAction
{
    public function __construct(
        private AccountTransport $transport,
        private AccountInput $input,
        private AccountAttempts $attempts,
        private UserAuthentication $authentication,
        private ActivateInvitationResponder $responder
    ) {
    }

    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        $fields = $this->transport->object($request);
        $this->attempts->check($request, 'activation', 15);
        [$user, $credential, $password] = $this->input->activation($fields);
        try {
            $tokens = $this->authentication->activate($user, $credential, $password, false, AnonymousId::generate());
        } catch (AuthenticationRequired | StateConflict) {
            throw new StateConflict();
        }

        return $this->responder->respond($tokens);
    }
}
