<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration
{
    public function up(?Connection $connection = null): void
    {
        ($connection ?? DB::connection())->table('access_activation_grants')
            ->where('recoverable', false)
            ->where('state->delivery->status', 'claimed')
            ->whereNotNull('state->delivery->material')
            ->whereNull('state->consumed')->whereNull('state->revoked')
            ->update(['recoverable' => true]);
    }

    public function down(): void
    {
        // Preserve repaired projections on rollback; the original table migration owns their lifetime.
    }
};
