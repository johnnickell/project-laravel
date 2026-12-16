<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Me;

use App\Adapter\Http\Responder\Api\V1\Me\CurrentPrincipalResponder;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class CurrentPrincipalAction
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipalResponder $responder
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $context = $request->attributes->get(SecurityContext::class);
        $principal = $context instanceof SecurityContext ? $context->getAuthenticatedAuthority() : null;
        if (! $principal instanceof AuthenticatedUserPrincipal) {
            throw new AuthenticationRequired();
        }
        try {
            $identity = $this->queries->fetch(new GetUserById($principal->getUserId()));
        } catch (ResourceNotFound) {
            throw new AuthenticationRequired();
        }
        if (
            ! $identity instanceof UserView || ! $identity->getUserId()->equals($principal->getUserId())
            || $identity->getState() !== UserState::ACTIVE
        ) {
            throw new AuthenticationRequired();
        }

        return $this->responder->respond($identity, $principal);
    }
}
