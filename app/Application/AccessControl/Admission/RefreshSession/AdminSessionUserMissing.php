<?php

declare(strict_types=1);

namespace App\Application\AccessControl\Admission\RefreshSession;

use Fight\Common\Application\Error\Exception\PermissionDenied;

/**
 * No matching target User exists; the caller's route decides how to conceal that
 */
final class AdminSessionUserMissing extends PermissionDenied
{
}
