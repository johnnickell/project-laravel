<?php

declare(strict_types=1);

namespace App\Adapter\AccessControl\Postgres;

use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * @property-read string $id
 * @property-read string $email
 * @property-read string $state
 * @property-read string $created_at
 * @property-read string $updated_at
 * @property-read ?string $password_hash
 * @property-read int $authentication_version
 * @property-read int $authentication_authority_revision
 * @property-read list<string> $role_ids
 * @property-read int $authorization_assignment_revision
 * @property-read ?string $pending_email
 * @property-read int $email_change_reservation_revision
 * @property-read int $canonical_email_revision
 */
final class UserRecord extends Model
{
    #[Override]
    public $incrementing = false;
    #[Override]
    public $timestamps = false;

    #[Override]
    protected $keyType = 'string';
    #[Override]
    protected $table = 'access_users';
    #[Override]
    protected $hidden = ['password_hash'];
    /** @var array<string, string> */
    #[Override]
    protected $casts = [
        'authentication_version'            => 'integer',
        'authentication_authority_revision' => 'integer',
        'role_ids'                          => 'array',
        'authorization_assignment_revision' => 'integer',
        'email_change_reservation_revision' => 'integer',
        'canonical_email_revision'          => 'integer'
    ];
}
