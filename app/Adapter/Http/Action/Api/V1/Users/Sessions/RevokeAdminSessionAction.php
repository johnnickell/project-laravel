<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Sessions;

use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\ValidateRevocationReason;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\RevokeAdminSessionResponder;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionUserMissing;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;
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
    public function __construct(
        private AdminSessionAdmission $admission,
        private CommandBus $commands,
        private RevokeAdminSessionResponder $responder
    ) {
    }

    #[RequiresPermission(AdminSessionAdmission::REVOKE)]
    #[Middleware(ValidateRevocationReason::class)]
    public function handle(Request $request, string $userId, string $sessionId): JSendResponse
    {
        $reason = $request->attributes->get(SessionRevocationReason::class);
        if (! $reason instanceof SessionRevocationReason) {
            throw new LogicException('The route has no validated revocation reason.');
        }
        $target = AdminSessionInput::user($userId);
        $session = AdminSessionInput::session($sessionId);
        try {
            $this->admission->withRevocation($target, $session, $reason, function (RevokeSession $command): void {
                try {
                    $this->commands->execute($command);
                } catch (ResourceNotFound | RuleViolation | PermissionDenied) {
                    throw new StateConflict();
                }
            }, http: true);
        } catch (AdminSessionUserMissing) {
            throw new StateConflict();
        }

        return $this->responder->respond();
    }
}
