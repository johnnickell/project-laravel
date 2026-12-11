<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl\Http;

use Fight\Common\Adapter\Http\Error\SafeHttpMetadata;
use Fight\Common\Adapter\Http\Error\SafeHttpPresentation;
use Fight\Common\Adapter\Http\Error\SafeHttpProjector;
use Throwable;

/**
 * Selects the API's Bearer challenge without reclassifying exceptions
 */
final class ApiFailurePresentation implements SafeHttpProjector
{
    public function project(Throwable $failure, int $status): ?SafeHttpPresentation
    {
        return $status === 401 ? new SafeHttpPresentation(metadata: new SafeHttpMetadata(challenge: 'Bearer')) : null;
    }
}
