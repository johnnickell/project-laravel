<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Invitations;

use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;

final class IssueInvitationResponder
{
    public function respond(UserId $id): JSendResponse
    {
        return new JSendResponse(['status' => 'success', 'data' => ['user_id' => $id->toString()]], JSendResponse::HTTP_CREATED);
    }

    public function unconfirmed(UserId $id): JSendResponse
    {
        return new JSendResponse([
            'status'  => 'error',
            'message' => 'The invitation may have been recorded. Do not submit it again.',
            'data'    => ['user_id' => $id->toString()]
        ], JSendResponse::HTTP_INTERNAL_SERVER_ERROR);
    }
}
