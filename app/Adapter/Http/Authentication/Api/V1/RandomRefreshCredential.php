<?php

declare(strict_types=1);

namespace App\Adapter\Http\Authentication\Api\V1;

use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;

final class RandomRefreshCredential implements RefreshCredentialGenerator
{
    public function generate(): RefreshCredential
    {
        return RefreshCredential::fromString(bin2hex(random_bytes(32)));
    }
}
