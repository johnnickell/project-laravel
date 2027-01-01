<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Sessions;

use App\Adapter\Http\Input\Api\V1\Users\Sessions\AdminSessionInput;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use App\Adapter\Http\Responder\Api\V1\Users\Sessions\ListAdminSessionsResponder;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\SessionOperationAuthorization;
use Fight\AccessControl\Adapter\Middleware\Laravel\PermissionMiddleware;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Fight\Common\Domain\Repository\ResultSet;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Routing\Route;
use LogicException;

/**
 * Lists usable sessions for one eligible other User.
 */
final readonly class ListAdminSessionsAction
{
    public function __construct(
        private QueryBus $queryBus,
        private ListAdminSessionsResponder $responder,
        private AdminSessionAdmission $admission,
        private SessionOperationAuthorization $authorization
    ) {
    }

    #[Validation(rules: [
        ['field' => 'page', 'label' => 'Page', 'rules' => 'match[/\A(?:[1-9][0-9]?[0-9]?|1000)\z/]'],
        ['field' => 'per_page', 'label' => 'Per page', 'rules' => 'match[/\A(?:[1-9][0-9]?|100)\z/]']
    ])]
    #[RequiresPermission(AdminSessionAdmission::READ)]
    #[Middleware(PermissionMiddleware::class)]
    #[Middleware(ValidateInput::class.':query')]
    public function handle(Request $request): JSendResponse
    {
        $route = $request->route();
        $userId = $request->route('userId');
        $input = $request->attributes->get(ApplicationData::class);
        $context = $request->attributes->get(SecurityContext::class);
        $request->attributes->remove(SecurityContext::class);
        if (
            ! $route instanceof Route || $route->getAction('uses') !== self::class.'@handle'
            || ! is_string($userId) || $userId !== $route->originalParameter('userId')
            || ! $input instanceof ApplicationData || ! $context instanceof SecurityContext
        ) {
            throw new LogicException('The route has no admitted and validated session list input.');
        }

        $pagination = AdminSessionInput::pagination($input);
        $target = AdminSessionInput::user($userId);
        ['actor' => $actor, 'currentSession' => $currentSession] = $this->admission->admitTarget(PermissionName::fromString(AdminSessionAdmission::READ), $target, $context);
        $query = new ListActiveSessions($actor, $target, $currentSession, $pagination);
        /** @var ResultSet<SessionView> $result */
        $result = $this->authorization->run($actor, $target, fn () => $this->queryBus->fetch($query));

        return $this->responder->respond($result);
    }
}
