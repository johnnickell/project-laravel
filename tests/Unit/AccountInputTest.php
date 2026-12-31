<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Input\Api\V1\Auth\AccountInput;
use Fight\Common\Application\Error\Exception\InvalidInput;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AccountInputTest extends TestCase
{
    private const string USER = '90de0733-8566-4fb6-8fd9-ac39d6cb1f4a';

    public function test_login_preserves_password_bytes_and_the_remember_choice(): void
    {
        $fields = (object) ['email' => 'member@example.test', 'password' => ' fixture pass ', 'remember' => true];

        self::assertSame(['member@example.test', ' fixture pass ', true], new AccountInput()->login($fields));
    }

    #[TestWith(['email', 'not-an-address'])]
    #[TestWith(['email', 'Member@example.test'])]
    #[TestWith(['remember', 'true'])]
    public function test_login_rejects_fields_outside_its_wire_contract(string $field, string $value): void
    {
        $fields = (object) ['email' => 'member@example.test', 'password' => 'fixture password', 'remember' => true];
        $fields->$field = $value;

        $this->expectException(InvalidInput::class);
        new AccountInput()->login($fields);
    }

    public function test_activation_parses_the_user_id_and_preserves_the_possession_inputs(): void
    {
        $fields = self::activationFields();

        [$user, $credential, $password] = new AccountInput()->activation($fields);

        self::assertSame(self::USER, $user->toString());
        self::assertSame(str_repeat('ab', 32), $credential);
        self::assertSame('fixture pass', $password);
    }

    #[TestWith(['user_id', 'zzzzzzzz-8566-4fb6-8fd9-ac39d6cb1f4a'])]
    #[TestWith(['password_confirmation', 'different password'])]
    public function test_activation_rejects_an_invalid_identity_or_unconfirmed_password(string $field, string $value): void
    {
        $fields = self::activationFields();
        $fields->$field = $value;

        $this->expectException(InvalidInput::class);
        new AccountInput()->activation($fields);
    }

    public function test_empty_body_operations_reject_extra_fields(): void
    {
        $this->expectException(InvalidInput::class);
        new AccountInput()->noFields((object) ['remember' => true]);
    }

    private static function activationFields(): object
    {
        return (object) [
            'user_id'               => self::USER,
            'credential'            => str_repeat('ab', 32),
            'password'              => 'fixture pass',
            'password_confirmation' => 'fixture pass'
        ];
    }
}
