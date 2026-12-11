<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl\Postgres;

use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * @property-read string $id
 * @property-read string $name
 * @property-read list<string> $permission_ids
 * @property-read bool $managed
 * @property-read string $created_at
 * @property-read string $updated_at
 * @property-read string $incarnation
 * @property-read int $revision
 */
final class RoleRecord extends Model
{
    #[Override]
    public $incrementing = false;
    #[Override]
    public $timestamps = false;

    #[Override]
    protected $keyType = 'string';
    #[Override]
    protected $table = 'access_roles';
    /** @var array<string, string> */
    #[Override]
    protected $casts = [
        'permission_ids' => 'array',
        'managed'        => 'boolean',
        'revision'       => 'integer'
    ];
}
