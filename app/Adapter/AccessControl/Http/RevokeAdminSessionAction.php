<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl\Http;

use App\Adapter\AccessControl\AdminSessions;
use App\Adapter\AccessControl\RevocationTargetRejected;
use App\Application\AccessControl\AdminSessionAdmission;
use App\Application\AccessControl\AdminSessionUserMissing;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;
use Fight\Common\Application\Error\Exception\StateConflict;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use LogicException;

/**
 * Revokes the exact requested session and returns no private audit data
 */
final readonly class RevokeAdminSessionAction
{
    public function __construct(private AdminSessions $sessions, private RevokeAdminSessionResponder $responder)
    {
    }

    #[RequiresPermission(AdminSessionAdmission::REVOKE)]
    #[Middleware(ValidateRevocationReason::class)]
    public function handle(Request $request, string $userId, string $sessionId): JSendResponse
    {
        $reason = $request->attributes->get(SessionRevocationReason::class);
        if (! $reason instanceof SessionRevocationReason) {
            throw new LogicException('The route has no validated revocation reason.');
        }

        try {
            $this->sessions->revokeAdmitted(
                AdminSessionInput::user($userId),
                AdminSessionInput::session($sessionId),
                $reason,
                AdminSessionInput::admitted($request)
            );
        } catch (RevocationTargetRejected | AdminSessionUserMissing) {
            throw new StateConflict();
        }

        return $this->responder->respond();
    }
}
