<?php

declare(strict_types=1);

namespace Tests\Postgres;

use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\DisposablePostgres;
use Tests\TestCase;

final class FirstAdminInvitationTest extends TestCase
{
    public function test_second_operator_cannot_admit_bootstrap_while_the_postgres_lock_is_held(): void
    {
        $holder = DisposablePostgres::connect($this->app, 'holder');
        $contender = DisposablePostgres::connect($this->app, 'contender');
        $this->app->instance(Connection::class, $contender);
        $holder->selectOne('select pg_advisory_lock(61835, 178)');
        try {
            self::assertSame(1, Artisan::call('access:bootstrap-first-admin', ['email' => 'contender@example.test', '--confirm-bootstrap' => true]));
            self::assertStringContainsString('Another first-admin bootstrap is in progress.', Artisan::output());
        } finally {
            $holder->selectOne('select pg_advisory_unlock(61835, 178)');
        }
    }

    public function test_rollback_suppresses_issuance_and_explicit_resume_keeps_the_reserved_identity(): void
    {
        $db = DisposablePostgres::connect($this->app);
        $this->app->instance(Connection::class, $db);
        $this->app->instance('db.connection', $db);
        $migrations = [
            require database_path('migrations/2026_09_01_000001_create_access_control_authority.php'),
            require database_path('migrations/2026_09_01_000002_create_first_admin_invitation.php')
        ];
        foreach ($migrations as $migration) {
            $migration->up($db);
        }
        // Avoid empty APP_KEY in arbitrary developer configuration without exposing any credential.
        $this->app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('K', 32)));
        Queue::fake();
        $arguments = ['email' => 'first@example.test', '--confirm-bootstrap' => true];
        try {
            $audit = $this->app->make(AuditEvidenceRepository::class);
            $fault = self::createStub(AuditEvidenceRepository::class);
            $fault->method('add')->willReturnCallback(static function ($evidence) use ($audit): void {
                if (($evidence->toArray()['action'] ?? null) === 'user.invited') {
                    throw new RuntimeException('Forced rollback before issuing commit.');
                }
                $audit->add($evidence);
            });
            $this->app->instance(AuditEvidenceRepository::class, $fault);

            self::assertSame(1, Artisan::call('access:bootstrap-first-admin', $arguments));
            self::assertSame(0, $db->table('access_activation_grants')->count());
            self::assertSame(0, $db->table('access_users')->count());
            Queue::assertNothingPushed();
            $reservation = $db->table('access_first_admin')->first(['user_id']);
            self::assertNotNull($reservation);
            self::assertSame(1, Artisan::call('access:bootstrap-first-admin', ['email' => 'other@example.test', '--confirm-bootstrap' => true]));

            $this->app->instance(AuditEvidenceRepository::class, $audit);
            self::assertSame(0, Artisan::call('access:bootstrap-first-admin', $arguments + ['--resume' => $reservation->user_id]));
            self::assertSame($reservation->user_id, $db->table('access_activation_grants')->sole()->user_id);
            self::assertSame($reservation->user_id, $db->table('access_user_roles')->sole()->user_id);
            Queue::assertCount(1);
        } finally {
            foreach (array_reverse($migrations) as $migration) {
                $migration->down($db);
            }
        }
    }
}
