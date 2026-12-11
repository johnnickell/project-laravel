<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl\Postgres;

use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * @property-read string $id
 * @property-read string $user_id
 * @property-read string $digest
 * @property-read list<string> $history
 * @property-read string $created_at
 * @property-read string $last_activity_at
 * @property-read ?string $rotated_at
 * @property-read string $idle_expires_at
 * @property-read string $absolute_expires_at
 * @property-read int $authentication_version
 * @property-read bool $remembered
 * @property-read int $revision
 * @property-read bool $revoked
 */
final class RefreshSessionRecord extends Model
{
    #[Override]
    public $incrementing = false;
    #[Override]
    public $timestamps = false;

    #[Override]
    protected $keyType = 'string';
    #[Override]
    protected $table = 'access_refresh_sessions';
    #[Override]
    protected $hidden = ['digest', 'history'];
    /** @var array<string, string> */
    #[Override]
    protected $casts = [
        'history'                => 'array',
        'authentication_version' => 'integer',
        'remembered'             => 'boolean',
        'revision'               => 'integer',
        'revoked'                => 'boolean'
    ];
}
