<?php

declare(strict_types=1);

namespace App\Adapter\Models;

use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * @property-read string $id
 * @property-read string $user_id
 * @property-read string $delivery_id
 * @property-read string $digest
 * @property-read string $expires_at
 * @property-read int $revision
 * @property-read bool $bootstrap
 * @property-read string $state
 */
final class ActivationGrantRecord extends Model
{
    #[Override]
    public $incrementing = false;
    #[Override]
    public $timestamps = false;

    #[Override]
    protected $keyType = 'string';
    #[Override]
    protected $table = 'access_activation_grants';
    #[Override]
    protected $hidden = ['digest', 'state'];
}
