<?php

declare(strict_types=1);

namespace App\Adapter\Http\Error;

use Fight\Common\Adapter\Http\Error\SafeHttpMetadata;
use Fight\Common\Adapter\Http\Error\SafeHttpPresentation;
use Fight\Common\Adapter\Http\Error\SafeHttpProjector;
use Fight\Common\Adapter\Validation\PublicFormValidationFailed;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Throwable;

/**
 * Presents the Bearer challenge and explicitly public field messages.
 */
final class ApiFailurePresentation implements SafeHttpProjector
{
    /**
     * Presents field errors only when every message exactly matches a rule exported for that field.
     *
     * @param  array<string, array{client_field: string, rules: list<array{message: string}>}>  $fields
     */
    public static function formFailure(
        array $fields,
        ValidationException $failure
    ): InvalidInput|PublicFormValidationFailed {
        $publicErrors = [];
        foreach ($failure->getErrors() as $field => $messages) {
            if (array_diff($messages, array_column($fields[$field]['rules'] ?? [], 'message')) !== []) {
                return new InvalidInput();
            }
            $publicErrors['body.'.$field] = $messages;
        }

        return PublicFormValidationFailed::fromErrors($publicErrors);
    }

    public function project(Throwable $failure, int $status): ?SafeHttpPresentation
    {
        return match (true) {
            $status === 401                                => new SafeHttpPresentation(
                metadata: new SafeHttpMetadata(challenge: 'Bearer')
            ),
            $failure instanceof PublicFormValidationFailed => new SafeHttpPresentation(
                data: ['fields' => $failure->getErrors()]
            ),
            default                                        => null,
        };
    }
}
