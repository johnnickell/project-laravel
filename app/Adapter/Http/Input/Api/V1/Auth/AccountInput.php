<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Api\V1\Auth;

use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use SensitiveParameter;
use stdClass;

/**
 * Validates the account wire without normalizing password bytes or looking up an identity.
 */
final class AccountInput
{
    public const int EMAIL_MAX = 254;
    public const int PASSWORD_MAX = 128;
    public const int NEW_PASSWORD_MIN = 8;

    /** @return array{string, string, bool} */
    public function login(#[SensitiveParameter] stdClass $input): array
    {
        $email = $input->email ?? null;
        $password = $input->password ?? null;
        $remember = $input->remember ?? null;
        if (
            count(get_object_vars($input)) !== 3 || ! is_string($email) || strlen($email) > self::EMAIL_MAX
            || ! self::validPassword($password, 1) || ! is_bool($remember)
        ) {
            throw new InvalidInput();
        }
        try {
            $canonical = EmailAddress::fromString($email)->canonical();
        } catch (DomainException) {
            throw new InvalidInput();
        }
        if ($canonical !== $email) {
            throw new InvalidInput();
        }

        return [$email, $password, $remember];
    }

    /** @return array{UserId, string, string} */
    public function activation(#[SensitiveParameter] stdClass $input): array
    {
        $user = $input->user_id ?? null;
        $credential = $input->credential ?? null;
        $password = $input->password ?? null;
        if (
            count(get_object_vars($input)) !== 4 || ! is_string($user) || strlen($user) !== 36
            || ! is_string($credential) || preg_match('/\A[0-9a-f]{64}\z/', $credential) !== 1
            || ! self::validPassword($password, self::NEW_PASSWORD_MIN) || $password !== ($input->password_confirmation ?? null)
        ) {
            throw new InvalidInput();
        }
        try {
            return [UserId::fromString($user), $credential, $password];
        } catch (DomainException) {
            throw new InvalidInput();
        }
    }

    public function noFields(#[SensitiveParameter] stdClass $input): void
    {
        if (get_object_vars($input) !== []) {
            throw new InvalidInput();
        }
    }

    /** @phpstan-assert-if-true string $password */
    private static function validPassword(#[SensitiveParameter] mixed $password, int $minimum): bool
    {
        return is_string($password) && ! str_contains($password, "\0")
            && mb_strlen($password, 'UTF-8') >= $minimum && mb_strlen($password, 'UTF-8') <= self::PASSWORD_MAX;
    }
}
