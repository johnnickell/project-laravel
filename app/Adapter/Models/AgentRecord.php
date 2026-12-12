<?php

declare(strict_types=1);

namespace App\Adapter\Models;

use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * @property-read string $id
 * @property-read string $name
 * @property-read string $state
 * @property-read string $credential_id
 * @property-read int $credential_revision
 * @property-read string $credential_envelope
 * @property-read list<string> $permission_ids
 * @property-read int $permission_assignment_revision
 * @property-read string $created_at
 * @property-read string $updated_at
 */
final class AgentRecord extends Model
{
    #[Override]
    public $incrementing = false;
    #[Override]
    public $timestamps = false;

    #[Override]
    protected $keyType = 'string';
    #[Override]
    protected $table = 'access_agents';
    #[Override]
    protected $hidden = ['credential_envelope'];
    /** @var array<string, string> */
    #[Override]
    protected $casts = [
        'credential_revision'            => 'integer',
        'permission_ids'                 => 'array',
        'permission_assignment_revision' => 'integer'
    ];
}
