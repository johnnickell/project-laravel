<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class () extends Migration
{
    public function up(?Connection $connection = null): void
    {
        $connection ??= DB::connection();
        $schema = $connection->getSchemaBuilder();
        $schema->create('access_first_admin', function (Blueprint $table): void {
            $table->boolean('singleton')->primary();
            $table->uuid('user_id');
            $table->text('email');
        });
        $connection->statement('alter table access_first_admin add check (singleton)');
        $schema->create('access_activation_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('access_users');
            $table->uuid('delivery_id')->unique();
            $table->char('digest', 64)->unique();
            $table->bigInteger('revision');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('next_attempt_at', 6);
            $table->boolean('recoverable');
            $table->jsonb('state');
            $table->index(['recoverable', 'next_attempt_at', 'delivery_id']);
            $table->index(['recoverable', 'expires_at', 'delivery_id']);
        });
    }

    public function down(?Connection $connection = null): void
    {
        $schema = ($connection ?? DB::connection())->getSchemaBuilder();
        $schema->dropIfExists('access_activation_grants');
        $schema->dropIfExists('access_first_admin');
    }
};
