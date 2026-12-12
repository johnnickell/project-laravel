<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Sessions;

use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\ValidateAdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\RevokeAdminSessionResponder;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use LogicException;

/**
 * Revokes the exact requested session and returns no private audit data.
 */
final readonly class RevokeAdminSessionAction
{
    public function __construct(private CommandBus $commandBus, private RevokeAdminSessionResponder $responder)
    {
    }

    #[RequiresPermission(AdminSessionAdmission::REVOKE)]
    #[Middleware(AdminSessionRequestAdmission::class)]
    #[Middleware(ValidateInput::class.':json-field')]
    #[Validation(formName: 'admin_session_revoke', rules: [
        ['field' => 'reason', 'label' => 'Reason', 'rules' => 'required|type[string]|max_length[500]']
    ])]
    #[Middleware(ValidateAdminSessionInput::class.':revoke')]
    public function handle(Request $request): JSendResponse
    {
        $command = $request->attributes->get(RevokeSession::class);
        if (! $command instanceof RevokeSession) {
            throw new LogicException('The route has no validated session revocation input.');
        }
        try {
            $this->commandBus->execute($command);
        } catch (ResourceNotFound | RuleViolation | PermissionDenied) {
            throw new StateConflict();
        }

        return $this->responder->respond();
    }
}
