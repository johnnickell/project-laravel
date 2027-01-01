<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Api\V1\Auth;

/**
 * Defines shared public account form limits and messages.
 */
final class AccountForm
{
    public const int PASSWORD_MAX = 128;
    public const array MESSAGES = [
        'required'   => 'Enter your %s.',
        'type'       => 'Enter text.',
        'min_length' => 'Enter at least %2$d characters.',
        'max_length' => 'Enter no more than %2$d characters.'
    ];
}
