<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Input\Api\V1\Auth\AccountForm;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use App\Adapter\Http\Responder\Api\V1\Auth\ActivateInvitationResponder;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use SensitiveParameter;

final readonly class ActivateInvitationAction
{
    private const string PASSWORD = 'required|type[string]|min_length[8]|max_length['.AccountForm::PASSWORD_MAX.']';

    public function __construct(
        private UserAuthentication $authentication,
        private ActivateInvitationResponder $responder
    ) {
    }

    #[Middleware(ValidateInput::class.':account,activation,15')]
    #[Validation(formName: 'invitation_activation', rules: [
        [
            'field'  => 'password',
            'label'  => 'new password',
            'rules'  => self::PASSWORD,
            'errors' => AccountForm::MESSAGES
        ],
        ['field' => 'password', 'label' => 'new password', 'rules' => 'match[/\A[^\x00]*\z/]', 'serverOnly' => true],
        [
            'field'  => 'password_confirmation',
            'label'  => 'password confirmation',
            'rules'  => self::PASSWORD.'|same[password]',
            'errors' => AccountForm::MESSAGES + ['same' => 'The passwords must match.']
        ],
        [
            'field'      => 'user_id',
            'label'      => 'user',
            'rules'      => 'required|type[string]|max_length[36]|uuid',
            'serverOnly' => true
        ],
        [
            'field'      => 'credential',
            'label'      => 'invitation credential',
            'rules'      => 'required|type[string]|match[/\A[0-9a-f]{64}\z/]',
            'serverOnly' => true
        ]
    ])]
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        /** @var ApplicationData $input Set by ValidateInput. */
        $input = $request->attributes->get(ApplicationData::class);
        /** @var array{user_id: string, credential: string, password: string} $fields */
        $fields = $input->toArray();
        ['user_id' => $userId, 'credential' => $credential, 'password' => $password] = $fields;
        try {
            $tokens = $this->authentication->activate(
                UserId::fromString($userId),
                $credential,
                $password,
                false,
                AnonymousId::generate()
            );
        } catch (AuthenticationRequired | StateConflict) {
            throw new StateConflict();
        }

        return $this->responder->respond($tokens);
    }
}
