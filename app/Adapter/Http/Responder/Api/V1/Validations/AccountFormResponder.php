<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Validations;

use Fight\Common\Adapter\Validation\PublicFormValidationFailed;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;

/**
 * Serves the build's public schema and uses it to allowlist field error messages.
 *
 * @phpstan-type FormSchema array{
 *     schema_version: int,
 *     form_name: string,
 *     revision: string,
 *     fields: array<string, array{client_field: string, rules: list<array{message: string}>}>
 * }
 */
final class AccountFormResponder
{
    public const string DIRECTORY = 'resources/validations';

    public function respond(string $form): JsonResponse
    {
        return new JsonResponse([
            'status' => 'success',
            'data'   => $this->schema($form) ?? throw new ResourceNotFound()
        ]);
    }

    public function failure(string $form, ValidationException $failure): InvalidInput|PublicFormValidationFailed
    {
        $fields = $this->schema($form)['fields'] ?? [];
        $publicErrors = [];
        foreach ($failure->getErrors() as $field => $messages) {
            if (array_diff($messages, array_column($fields[$field]['rules'] ?? [], 'message')) !== []) {
                return new InvalidInput();
            }
            $publicErrors['body.'.$field] = $messages;
        }

        return PublicFormValidationFailed::fromErrors($publicErrors);
    }

    /** @return FormSchema|null */
    private function schema(string $form): ?array
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $form) !== 1) {
            return null;
        }
        $path = base_path(self::DIRECTORY.'/'.$form.'.validations.json');

        /** @var FormSchema|null $schema The build checks the packaged JSON against the declarations. */
        $schema = is_file($path) ? File::json($path, JSON_THROW_ON_ERROR) : null;

        return $schema;
    }
}
