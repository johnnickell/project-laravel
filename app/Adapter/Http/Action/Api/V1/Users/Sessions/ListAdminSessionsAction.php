<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Sessions;

use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\ListAdminSessionsResponder;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\AdmittedSessionOperation;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Repository\ResultSet;
use Illuminate\Http\Request;

/**
 * Lists usable sessions for one eligible other User.
 */
final readonly class ListAdminSessionsAction
{
    public function __construct(
        private AdminSessionRequestAdmission $requests,
        private AdminSessionAdmission $admission,
        private AdmittedSessionOperation $admitted,
        private QueryBus $queries,
        private ListAdminSessionsResponder $responder
    ) {
    }

    #[RequiresPermission(AdminSessionAdmission::READ)]
    public function handle(Request $request, string $userId): JSendResponse
    {
        $pagination = AdminSessionInput::pagination($request);
        $context = $this->requests->take($request, ListActiveSessions::class, $userId);
        $target = AdminSessionInput::user($userId);
        ['actor' => $actor, 'currentSession' => $currentSession] = $this->admission->admitTarget(ListActiveSessions::class, $target, $context);
        $query = new ListActiveSessions($actor, $target, $currentSession, $pagination);
        /** @var ResultSet<SessionView> $result */
        $result = $this->admitted->run(ListActiveSessions::class, $actor, fn () => $this->queries->fetch($query));

        return $this->responder->respond($result);
    }
}
