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
        $connection->transaction(static function () use ($connection): void {
            $connection->statement('LOCK TABLE access_first_admin, access_users, access_activation_grants IN ACCESS EXCLUSIVE MODE');
            $schema = $connection->getSchemaBuilder();
            $schema->create('access_bootstrap_installation', static function (Blueprint $table): void {
                $table->boolean('singleton')->primary();
                $table->uuid('system_id')->nullable();
                $table->uuid('user_id')->nullable();
                $table->uuid('activation_delivery_id')->nullable();
                $table->timestampTz('occurred_at', 6)->nullable();
            });
            $connection->statement(
                'ALTER TABLE access_bootstrap_installation ADD CHECK '.'(singleton AND num_nonnulls(system_id, user_id, activation_delivery_id, occurred_at) IN (0, 4))'
            );

            $schema->table('access_activation_grants', static function (Blueprint $table): void {
                $table->dropUnique(['user_id']);
                $table->boolean('bootstrap')->default(false);
                $table->boolean('superseded')->default(false);
            });
            $connection->statement('CREATE UNIQUE INDEX access_activation_current ON access_activation_grants (user_id) WHERE NOT superseded');
            $connection->statement(
                "ALTER TABLE access_activation_grants ADD CHECK (NOT bootstrap OR state->>'origin' IS NOT DISTINCT FROM 'private_invitation')"
            );

            if (! $connection->table('access_first_admin')->exists() && ! $connection->table('access_users')->exists()) {
                $connection->table('access_bootstrap_installation')->insert(['singleton' => true]);
            }
        });
    }

    public function down(?Connection $connection = null): void
    {
        $connection ??= DB::connection();
        $connection->transaction(static function () use ($connection): void {
            $connection->statement('LOCK TABLE access_bootstrap_installation, access_activation_grants IN ACCESS EXCLUSIVE MODE');
            if (
                $connection->table('access_bootstrap_installation')->whereNotNull('user_id')->exists()
                || $connection->table('access_activation_grants')->where('bootstrap', true)->exists()
            ) {
                throw new LogicException('Preserve committed Super Admin bootstrap authority.');
            }
            $connection->statement('DROP INDEX access_activation_current');
            $schema = $connection->getSchemaBuilder();
            $schema->table('access_activation_grants', static function (Blueprint $table): void {
                $table->unique('user_id');
                $table->dropColumn(['bootstrap', 'superseded']);
            });
            $schema->drop('access_bootstrap_installation');
        });
    }
};
