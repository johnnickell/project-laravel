<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Sessions;

use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\RevokeAdminSessionResponder;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionUserMissing;
use App\Application\AccessControl\Admission\RefreshSession\SessionOperationAuthorization;
use Fight\AccessControl\Adapter\Middleware\Laravel\PermissionMiddleware;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Routing\Route;
use LogicException;

/**
 * Revokes the exact requested session and returns no private audit data.
 */
final readonly class RevokeAdminSessionAction
{
    public function __construct(
        private CommandBus $commandBus,
        private RevokeAdminSessionResponder $responder,
        private AdminSessionAdmission $admission,
        private SessionOperationAuthorization $authorization
    ) {
    }

    #[Validation(rules: [
        ['field' => 'reason', 'label' => 'Reason', 'rules' => 'required|type[string]|max_length[500]']
    ])]
    #[RequiresPermission(AdminSessionAdmission::REVOKE)]
    #[Middleware(PermissionMiddleware::class)]
    #[Middleware(ValidateInput::class.':json-field')]
    public function handle(Request $request): JSendResponse
    {
        $route = $request->route();
        $userId = $request->route('userId');
        $sessionId = $request->route('sessionId');
        $input = $request->attributes->get(ApplicationData::class);
        $context = $request->attributes->get(SecurityContext::class);
        $request->attributes->remove(SecurityContext::class);
        if (
            ! $route instanceof Route || $route->getAction('uses') !== self::class.'@handle'
            || ! is_string($userId) || $userId !== $route->originalParameter('userId')
            || ! is_string($sessionId) || $sessionId !== $route->originalParameter('sessionId')
            || ! $input instanceof ApplicationData || ! $context instanceof SecurityContext
            || ! is_string($value = $input->get('reason'))
        ) {
            throw new LogicException('The route has no admitted and validated session revocation input.');
        }

        $reason = AdminSessionInput::reason($value);
        $target = AdminSessionInput::user($userId);
        $session = AdminSessionInput::session($sessionId);
        try {
            ['actor' => $actor, 'currentSession' => $currentSession] = $this->admission->admitTarget(PermissionName::fromString(AdminSessionAdmission::REVOKE), $target, $context);
        } catch (AdminSessionUserMissing) {
            throw new StateConflict();
        }
        $this->admission->assertSessionOwner($target, $session);
        $command = new RevokeSession($actor, $currentSession, $session, $reason);
        try {
            $this->authorization->run($actor, $target, fn () => $this->commandBus->execute($command));
        } catch (ResourceNotFound | RuleViolation | PermissionDenied) {
            throw new StateConflict();
        }

        return $this->responder->respond();
    }
}
