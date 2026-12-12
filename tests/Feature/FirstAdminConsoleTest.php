<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class FirstAdminConsoleTest extends TestCase
{
    public function test_bootstrap_requires_explicit_confirmation(): void
    {
        self::assertSame(2, Artisan::call('access:bootstrap-first-admin', ['email' => 'admin@example.test']));
        self::assertStringContainsString('confirmation', Artisan::output());
    }
}
