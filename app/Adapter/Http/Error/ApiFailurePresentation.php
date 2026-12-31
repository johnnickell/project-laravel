<?php

declare(strict_types=1);

namespace App\Adapter\Http\Error;

use Fight\Common\Adapter\Http\Error\SafeHttpMetadata;
use Fight\Common\Adapter\Http\Error\SafeHttpPresentation;
use Fight\Common\Adapter\Http\Error\SafeHttpProjector;
use Fight\Common\Adapter\Validation\PublicFormValidationFailed;
use Throwable;

/**
 * Presents the Bearer challenge and explicitly public field messages.
 */
final class ApiFailurePresentation implements SafeHttpProjector
{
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
