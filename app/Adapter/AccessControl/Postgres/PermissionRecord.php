<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl\Postgres;

use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * @property-read string $id
 * @property-read string $name
 * @property-read string $tier
 * @property-read bool $managed
 * @property-read string $created_at
 * @property-read string $updated_at
 */
final class PermissionRecord extends Model
{
    #[Override]
    public $incrementing = false;

    #[Override]
    public $timestamps = false;

    #[Override]
    protected $keyType = 'string';

    #[Override]
    protected $table = 'access_permissions';

    /** @var array<string, string> */
    #[Override]
    protected $casts = [
        'managed' => 'boolean',
    ];
}
