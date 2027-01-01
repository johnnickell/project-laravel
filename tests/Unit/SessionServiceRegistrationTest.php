<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Providers\FightServiceProvider;
use App\Application\AccessControl\Admission\RefreshSession\SessionOperationAuthorization;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\QueryHandler\ListActiveSessionsHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionAdministrationAuthorization;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Auth\Hmac\HmacAuthenticator;
use Fight\Common\Adapter\Auth\Hmac\HmacRequestService;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\ServiceContainer\Laravel\PersistenceServiceProvider;
use Fight\Common\Application\Auth\Authenticator;
use Fight\Common\Application\Auth\RequestService;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SessionServiceRegistrationTest extends TestCase
{
    #[TestWith([ListActiveSessionsHandler::class, SessionOperationAuthorization::LIST, SessionOperationAuthorization::REVOKE])]
    #[TestWith([RevokeSessionHandler::class, SessionOperationAuthorization::REVOKE, SessionOperationAuthorization::LIST])]
    public function test_handler_factory_admits_only_the_owning_operation_and_consumes_it(
        string $handler,
        string $operation,
        string $otherOperation
    ): void {
        $app = $this->application();
        $connection = self::createStub(Connection::class);
        $connection->method('getDriverName')->willReturn('pgsql');
        $app->instance(Connection::class, $connection);
        $scope = $app->make($operation);
        $actor = UserId::generate();
        $target = UserId::generate();
        $authority = $app->contextual[$handler][SessionAdministrationAuthorization::class]($app);
        self::assertInstanceOf(SessionOperationAuthorization::class, $authority);

        $scope->run($actor, $target, static function () use ($authority, $actor, $target): void {
            $authority->assertCanManageSessions($actor, $target);
            try {
                $authority->assertCanManageSessions($actor, $target);
                self::fail('The admitted operation was not consumed.');
            } catch (SessionAdministrationAuthorizationException $failure) {
                self::assertSame('Session administration is not authorized.', $failure->getMessage());
            }
        });
        $this->expectException(SessionAdministrationAuthorizationException::class);
        $app->make($otherOperation)->run($actor, $target, static fn () => $authority->assertCanManageSessions($actor, $target));
    }

    public function test_handler_factory_builds_authority_with_the_postgres_operation_scope(): void
    {
        $app = $this->application();
        $connection = self::createStub(Connection::class);
        $connection->method('getDriverName')->willReturn('pgsql');
        $app->instance(Connection::class, $connection);

        $authority = $app->contextual[RevokeSessionHandler::class][SessionAdministrationAuthorization::class]($app);

        self::assertInstanceOf(SessionOperationAuthorization::class, $authority);
        self::assertSame($app->make(SessionOperationAuthorization::REVOKE), $authority);
    }

    public function test_handler_factory_refuses_to_build_authority_for_other_database_drivers(): void
    {
        $app = $this->application();
        $connection = self::createStub(Connection::class);
        $connection->method('getDriverName')->willReturn('sqlite');
        $app->instance(Connection::class, $connection);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Admin session authority requires PostgreSQL.');
        $app->contextual[RevokeSessionHandler::class][SessionAdministrationAuthorization::class]($app);
    }

    #[TestWith([
        Authenticator::class,
        HmacAuthenticator::class,
        ['hmac.public', 'hmac.private', 'hmac.time_tolerance']
    ])]
    #[TestWith([RequestService::class, HmacRequestService::class, ['hmac.public', 'hmac.private']])]
    #[TestWith([TokenDecoder::class, JwtDecoder::class, ['jwt.secret', 'jwt.algorithm']])]
    #[TestWith([TokenEncoder::class, JwtEncoder::class, ['jwt.secret', 'jwt.algorithm']])]
    public function test_security_factory_selects_its_configured_implementation_without_other_providers(
        string $port,
        string $implementation,
        array $keys
    ): void {
        $app = $this->application();
        $settings = [
            'hmac.public'         => 'fixture-client',
            'hmac.private'        => str_repeat('ab', 32),
            'hmac.time_tolerance' => 60,
            'jwt.secret'          => str_repeat('cd', 32),
            'jwt.algorithm'       => 'HS256'
        ];
        $read = [];
        $config = self::createStub(Repository::class);
        $config->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use ($settings, &$read): mixed {
                $read[] = $key;

                return $settings[substr($key, strlen('fight.security.'))] ?? $default;
            }
        );
        $app->instance('config', $config);

        $adapter = $app->make($port);

        self::assertInstanceOf($implementation, $adapter);
        self::assertSame($adapter, $app->make($port));
        self::assertSame(array_map(static fn (string $key): string => 'fight.security.'.$key, $keys), $read);
    }

    private function application(): Application
    {
        $app = $this->getMockBuilder(Application::class)->onlyMethods(['register'])->getMock();
        $app->expects(self::once())->method('register')->with(PersistenceServiceProvider::class);
        new FightServiceProvider($app)->register();

        return $app;
    }
}
