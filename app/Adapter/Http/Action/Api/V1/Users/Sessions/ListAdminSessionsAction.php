<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Sessions;

use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\ValidateAdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\ListAdminSessionsResponder;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Repository\ResultSet;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use LogicException;

/**
 * Lists usable sessions for one eligible other User.
 */
final readonly class ListAdminSessionsAction
{
    public function __construct(private QueryBus $queryBus, private ListAdminSessionsResponder $responder)
    {
    }

    #[RequiresPermission(AdminSessionAdmission::READ)]
    #[Middleware(AdminSessionRequestAdmission::class)]
    #[Middleware(ValidateInput::class.':query')]
    #[Validation(formName: 'admin_session_list', rules: [
        ['field' => 'page', 'label' => 'Page', 'rules' => 'match[/\A(?:[1-9][0-9]?[0-9]?|1000)\z/]'],
        ['field' => 'per_page', 'label' => 'Per page', 'rules' => 'match[/\A(?:[1-9][0-9]?|100)\z/]']
    ])]
    #[Middleware(ValidateAdminSessionInput::class.':list')]
    public function handle(Request $request): JSendResponse
    {
        $query = $request->attributes->get(ListActiveSessions::class);
        if (! $query instanceof ListActiveSessions) {
            throw new LogicException('The route has no validated session list input.');
        }
        /** @var ResultSet<SessionView> $result */
        $result = $this->queryBus->fetch($query);

        return $this->responder->respond($result);
    }
}
