<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Sessions;

use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\ListAdminSessionsResponder;
use App\Adapter\Services\AdminSessions;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;
use Illuminate\Http\Request;

/**
 * Lists usable sessions for one eligible other User
 */
final readonly class ListAdminSessionsAction
{
    public function __construct(private AdminSessions $sessions, private ListAdminSessionsResponder $responder)
    {
    }

    #[RequiresPermission(AdminSessionAdmission::READ)]
    public function handle(Request $request, string $userId): JSendResponse
    {
        return $this->responder->respond($this->sessions->listForRequest(
            $request,
            $userId,
            AdminSessionInput::pagination($request)
        ));
    }
}
