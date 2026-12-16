<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Validations;

use App\Adapter\Http\Input\Api\V1\Auth\AccountInput;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Illuminate\Http\JsonResponse;

/**
 * Publishes only supported public form rules, never package authority or internal spec.
 */
final class AccountFormResponder
{
    public function respond(string $form): JsonResponse
    {
        $fields = match ($form) {
            'login' => [
                'email'    => self::field('email', 'email address', 1, AccountInput::EMAIL_MAX),
                'password' => self::field('password', 'password', 1, AccountInput::PASSWORD_MAX)
            ],
            'invitation_activation' => [
                'password'              => self::field('password', 'new password', AccountInput::NEW_PASSWORD_MIN, AccountInput::PASSWORD_MAX),
                'password_confirmation' => self::field('passwordConfirmation', 'password confirmation', AccountInput::NEW_PASSWORD_MIN, AccountInput::PASSWORD_MAX,
                    ['type' => 'Same', 'args' => ['password'], 'message' => 'The passwords must match.', 'depends_on' => ['password']])
            ],
            default => throw new ResourceNotFound(),
        };
        $schema = ['schema_version' => 1, 'form_name' => $form, 'fields' => $fields];
        $schema['revision'] = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));

        return new JsonResponse(['status' => 'success', 'data' => $schema]);
    }

    /**
     * @param  array{type: string, args: list<string>, message: string, depends_on: list<string>}  ...$additional
     *
     * @return array{client_field: string, rules: list<array{type: string, args: list<string>, message: string, depends_on: list<string>}>}
     */
    private static function field(string $name, string $label, int $min, int $max, array ...$additional): array
    {
        return ['client_field' => $name, 'rules' => [
            ['type' => 'Required', 'args' => [], 'message' => 'Enter your '.$label.'.', 'depends_on' => []],
            ['type' => 'Type', 'args' => ['string'], 'message' => 'Enter text.', 'depends_on' => []],
            ['type' => 'MinLength', 'args' => [(string) $min], 'message' => 'Enter at least '.$min.' characters.', 'depends_on' => []],
            ['type' => 'MaxLength', 'args' => [(string) $max], 'message' => 'Enter no more than '.$max.' characters.', 'depends_on' => []],
            ...$additional
        ]];
    }
}
