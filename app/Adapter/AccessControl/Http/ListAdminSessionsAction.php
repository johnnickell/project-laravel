<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl\Http;

use App\Adapter\AccessControl\AdminSessions;
use App\Application\AccessControl\AdminSessionAdmission;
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
        return $this->responder->respond($this->sessions->listAdmitted(
            AdminSessionInput::user($userId),
            AdminSessionInput::pagination($request),
            AdminSessionInput::admitted($request)
        ));
    }
}
