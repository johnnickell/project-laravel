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
        $schema->create('access_agents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('name');
            $table->string('state', 32);
            $table->uuid('credential_id')->unique();
            $table->bigInteger('credential_revision');
            $table->text('credential_envelope');
            $table->bigInteger('permission_assignment_revision');
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
        });
        $schema->create('access_agent_permissions', function (Blueprint $table): void {
            $table->foreignUuid('agent_id')->constrained('access_agents');
            $table->foreignUuid('permission_id')->constrained('access_permissions');
            $table->primary(['agent_id', 'permission_id']);
            $table->index('permission_id');
        });
    }

    public function down(?Connection $connection = null): void
    {
        $schema = ($connection ?? DB::connection())->getSchemaBuilder();
        $schema->dropIfExists('access_agent_permissions');
        $schema->dropIfExists('access_agents');
    }
};
