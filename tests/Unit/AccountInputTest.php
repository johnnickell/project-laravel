<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Auth\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\V1\Auth\LoginAction;
use App\Adapter\Http\Action\Api\V1\Auth\RefreshAction;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Fight\Common\Application\Validation\ValidationService;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class AccountInputTest extends TestCase
{
    private const string USER = '90de0733-8566-4fb6-8fd9-ac39d6cb1f4a';

    #[TestWith(['email', 'not-an-address'])]
    #[TestWith(['email', 'Member@example.test'])]
    #[TestWith(['remember', 'true'])]
    public function test_login_rejects_fields_outside_its_wire_contract(string $field, string $value): void
    {
        $fields = ['email' => 'member@example.test', 'password' => 'fixture password', 'remember' => true];
        $fields[$field] = $value;

        $this->expectException(ValidationException::class);
        self::validate(LoginAction::class, $fields);
    }

    #[TestWith(['user_id', 'zzzzzzzz-8566-4fb6-8fd9-ac39d6cb1f4a'])]
    #[TestWith(['password_confirmation', 'different password'])]
    public function test_activation_rejects_an_invalid_identity_or_unconfirmed_password(string $field, string $value): void
    {
        $fields = self::activationFields();
        $fields[$field] = $value;

        $this->expectException(ValidationException::class);
        self::validate(ActivateInvitationAction::class, $fields);
    }

    public function test_empty_body_operations_reject_extra_fields(): void
    {
        $this->expectException(InvalidInput::class);
        self::validate(RefreshAction::class, ['remember' => true]);
    }

    private static function validate(string $action, array $fields): array
    {
        $declaration = new ReflectionMethod($action, 'handle')->getAttributes(Validation::class)[0]->newInstance();

        return new ValidationService()->validateDeclared($fields, $declaration)->toArray();
    }

    private static function activationFields(): array
    {
        return [
            'user_id'               => self::USER,
            'credential'            => str_repeat('ab', 32),
            'password'              => 'fixture pass',
            'password_confirmation' => 'fixture pass'
        ];
    }
}
