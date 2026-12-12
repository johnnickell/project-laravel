<?php

declare(strict_types=1);

namespace App\Adapter\Models;

use Illuminate\Database\Eloquent\Model;
use Override;

final class AgentPermissionAssignmentRecord extends Model
{
    #[Override]
    public $incrementing = false;
    #[Override]
    public $timestamps = false;

    #[Override]
    protected $table = 'access_agent_permissions';
}
