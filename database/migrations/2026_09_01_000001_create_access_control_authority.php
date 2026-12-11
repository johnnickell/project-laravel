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
        $schema->create('access_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('email');
            $table->text('canonical_email')->collation('C')->storedAs('lower(email collate "C")')->unique();
            $table->string('state', 32);
            $table->text('password_hash')->nullable();
            $table->text('pending_email')->nullable();
            $table->bigInteger('authentication_version');
            $table->bigInteger('authentication_authority_revision');
            $table->bigInteger('authorization_assignment_revision');
            $table->bigInteger('email_change_reservation_revision');
            $table->bigInteger('canonical_email_revision');
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
        });
        $schema->create('access_roles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('name')->collation('C')->unique();
            $table->boolean('managed');
            $table->uuid('incarnation');
            $table->integer('revision');
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
        });
        $schema->create('access_permissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('name')->collation('C')->unique();
            $table->string('tier', 32);
            $table->boolean('managed');
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
        });
        $schema->create('access_user_roles', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->constrained('access_users');
            $table->foreignUuid('role_id')->constrained('access_roles');
            $table->primary(['user_id', 'role_id']);
            $table->index('role_id');
        });
        $schema->create('access_role_permissions', function (Blueprint $table): void {
            $table->foreignUuid('role_id')->constrained('access_roles');
            $table->foreignUuid('permission_id')->constrained('access_permissions');
            $table->primary(['role_id', 'permission_id']);
            $table->index('permission_id');
        });
        $schema->create('access_refresh_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('access_users');
            $table->timestampTz('created_at', 6);
            $table->timestampTz('last_activity_at', 6);
            $table->timestampTz('rotated_at', 6)->nullable();
            $table->timestampTz('idle_expires_at', 6);
            $table->timestampTz('absolute_expires_at', 6);
            $table->bigInteger('authentication_version');
            $table->boolean('remembered');
            $table->boolean('revoked');
            $table->bigInteger('revision');
            $table->index(['user_id', 'created_at', 'id']);
        });
        $schema->create('access_session_digests', function (Blueprint $table): void {
            $table->char('digest', 64)->primary();
            $table->foreignUuid('session_id')->constrained('access_refresh_sessions');
            $table->integer('history_ordinal')->nullable();
            $table->unique(['session_id', 'history_ordinal']);
        });
        $connection->statement('create unique index access_session_current_digest on access_session_digests (session_id) where history_ordinal is null');
        $connection->statement("alter table access_session_digests add check (digest ~ '^[0-9a-f]{64}$' and history_ordinal >= 0)");
        $connection->statement('alter table access_users add check (authentication_version >= 1 and least(authentication_authority_revision, authorization_assignment_revision, email_change_reservation_revision, canonical_email_revision) >= 0)');
        $connection->statement('alter table access_roles add check (revision between 1 and 999999999)');
        $connection->statement('alter table access_refresh_sessions add check (authentication_version >= 1 and revision >= 0)');
        $schema->create('access_restricted_audit', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->jsonb('evidence');
        });
    }

    public function down(?Connection $connection = null): void
    {
        $schema = ($connection ?? DB::connection())->getSchemaBuilder();
        foreach (['restricted_audit', 'session_digests', 'refresh_sessions', 'role_permissions', 'user_roles', 'permissions', 'roles', 'users'] as $table) {
            $schema->dropIfExists('access_'.$table);
        }
    }
};
