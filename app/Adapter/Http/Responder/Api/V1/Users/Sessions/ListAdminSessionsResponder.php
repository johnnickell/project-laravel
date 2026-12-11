<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Users\Sessions;

use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\Common\Adapter\Http\Laravel\JSendResponse;
use Fight\Common\Domain\Repository\ResultSet;

/**
 * Presents only the approved session wire fields, never the package entity
 */
final class ListAdminSessionsResponder
{
    /** @param ResultSet<SessionView> $page */
    public function respond(ResultSet $page): JSendResponse
    {
        $records = [];
        foreach ($page as $session) {
            $records[] = [
                'session_id'          => $session->getSessionId()->toString(),
                'browser_family'      => 'Unknown',
                'device_class'        => 'unknown',
                'created_at'          => $session->getCreatedAt()->format(DATE_ATOM),
                'last_activity_at'    => $session->getLastActivityAt()->format(DATE_ATOM),
                'idle_expires_at'     => $session->getIdleExpiresAt()->format(DATE_ATOM),
                'absolute_expires_at' => $session->getAbsoluteExpiresAt()->format(DATE_ATOM),
                'remembered'          => $session->isRemembered(),
                'current'             => $session->isCurrent()
            ];
        }

        return new JSendResponse(['status' => 'success', 'data' => [
            'page'          => $page->page(),
            'per_page'      => $page->perPage(),
            'total_pages'   => $page->totalPages(),
            'total_records' => $page->totalRecords(),
            'records'       => $records
        ]]);
    }
}
