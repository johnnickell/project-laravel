<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl;

use Fight\Common\Application\Error\Exception\PermissionDenied;

/**
 * Distinguishes an unusable transaction target from failed request admission
 */
final class RevocationTargetRejected extends PermissionDenied
{
}
