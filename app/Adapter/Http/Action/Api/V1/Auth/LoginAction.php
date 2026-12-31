<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth;

use App\Adapter\Http\Input\Api\V1\Auth\AccountForm;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use App\Adapter\Http\Responder\Api\V1\Auth\LoginResponder;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use SensitiveParameter;

final readonly class LoginAction
{
    private const int EMAIL_MAX = 254;

    public function __construct(private UserAuthentication $authentication, private LoginResponder $responder)
    {
    }

    #[Middleware(ValidateInput::class.':account,login,30')]
    #[Validation(formName: 'login', rules: [
        [
            'field'  => 'email',
            'label'  => 'email address',
            'rules'  => 'required|type[string]|min_length[1]|max_length['.self::EMAIL_MAX.']',
            'errors' => AccountForm::MESSAGES
        ],
        // Email must already be canonical and within the byte limit, not just the character limit.
        [
            'field'      => 'email',
            'label'      => 'email address',
            'rules'      => 'email|match[/\A(?![\s\S]{'.(self::EMAIL_MAX + 1).'})[^A-Z]*\z/]',
            'serverOnly' => true
        ],
        [
            'field'  => 'password',
            'label'  => 'password',
            'rules'  => 'required|type[string]|min_length[1]|max_length['.AccountForm::PASSWORD_MAX.']',
            'errors' => AccountForm::MESSAGES
        ],
        ['field' => 'password', 'label' => 'password', 'rules' => 'match[/\A[^\x00]*\z/]', 'serverOnly' => true],
        ['field' => 'remember', 'label' => 'remember', 'rules' => 'required|type[bool]', 'serverOnly' => true]
    ])]
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        /** @var ApplicationData $input Set by ValidateInput. */
        $input = $request->attributes->get(ApplicationData::class);
        /** @var array{email: string, password: string, remember: bool} $fields */
        $fields = $input->toArray();
        ['email' => $email, 'password' => $password, 'remember' => $remember] = $fields;

        return $this->responder->respond($this->authentication->login($email, $password, $remember));
    }
}
