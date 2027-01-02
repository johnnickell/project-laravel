<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Invitations;

use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use App\Adapter\Http\Responder\Api\V1\Invitations\IssueInvitationResponder;
use App\Adapter\Persistence\Transaction\InvitationCommitUnconfirmed;
use Fight\AccessControl\Adapter\Middleware\Laravel\PermissionMiddleware;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatchFailed;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use LogicException;
use SensitiveParameter;
use Throwable;

final readonly class IssueInvitationAction
{
    public const string PERMISSION = 'INVITE_USERS';

    public function __construct(
        private CommandBus $commandBus,
        private IssueInvitationResponder $responder,
        private SafeHttpDiagnostics $diagnostics
    ) {
    }

    #[Validation(rules: [['field' => 'email', 'label' => 'email address', 'rules' => 'required|type[string]|email']])]
    #[RequiresPermission(self::PERMISSION)]
    #[Middleware(PermissionMiddleware::class)]
    #[Middleware(ValidateInput::class.':json-field')]
    public function handle(#[SensitiveParameter] Request $request): JSendResponse
    {
        $input = $request->attributes->get(ApplicationData::class);
        $context = $request->attributes->get(SecurityContext::class);
        if (
            ! $context instanceof SecurityContext || ! ($actor = $context->getAuthenticatedAuthority()) instanceof AuthenticatedUserPrincipal
            || ! $input instanceof ApplicationData || ! is_string($email = $input->get('email'))
        ) {
            throw new LogicException('Invitation issuance requires an admitted User and validated email.');
        }

        $id = UserId::generate();
        try {
            $this->commandBus->execute(new InvitePendingUser($actor->getUserId(), $id, EmailAddress::fromString($email)));
        } catch (StateConflict) {
            throw new StateConflict();
        } catch (InvitationCommitUnconfirmed | EventDispatchFailed $failure) {
            try {
                $this->diagnostics->report($failure);
            } catch (Throwable) {
                // A diagnostics failure must not replace the known issuance outcome.
            }

            if ($failure instanceof InvitationCommitUnconfirmed) {
                return $this->responder->unconfirmed($id);
            }
            // UserInvited only wakes durable delivery after the invitation has committed.
        }

        return $this->responder->respond($id);
    }
}
