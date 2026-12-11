<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Users\Sessions;

use Fight\Common\Adapter\Http\Laravel\JSendResponse;

/**
 * A completed revocation has no public resource or audit body
 */
final class RevokeAdminSessionResponder
{
    public function respond(): JSendResponse
    {
        return JSendResponse::success();
    }
}
