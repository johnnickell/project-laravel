<?php

declare(strict_types=1);

namespace App\Providers;

use App\Adapter\Clock\SystemClock;
use App\Adapter\Http\Authentication\Api\V1\BearerAuthentication;
use App\Adapter\Http\Error\ApiFailurePresentation;
use App\Adapter\Http\Error\RedactedHttpDiagnostics;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Adapter\Persistence\Postgres\PostgresAudit;
use App\Adapter\Persistence\Postgres\PostgresPermissions;
use App\Adapter\Persistence\Postgres\PostgresRefreshSessions;
use App\Adapter\Persistence\Postgres\PostgresRoles;
use App\Adapter\Persistence\Postgres\PostgresUsers;
use App\Adapter\Services\AdminSessions;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Adapter\Auth\Hmac\HmacAuthenticator;
use Fight\Common\Adapter\Auth\Hmac\HmacRequestService;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpProjector;
use Fight\Common\Adapter\Http\Laravel\SafeLaravelExceptionHandler;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Adapter\Persistence\Laravel\LaravelTransactionalUnitOfWork;
use Fight\Common\Adapter\ServiceContainer\Laravel\PersistenceServiceProvider;
use Fight\Common\Application\Auth\Authenticator;
use Fight\Common\Application\Auth\RequestService;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Connection;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class FightServiceProvider extends ServiceProvider
{
    /**
     * Registers the retained transaction and fail-closed security integration
     */
    public function register(): void
    {
        $this->app->register(PersistenceServiceProvider::class);

        $this->app->singletonIf(Clock::class, SystemClock::class);
        $this->app->singletonIf(EventDispatcher::class, SimpleEventDispatcher::class);
        $this->app->bindIf(AuthenticationContextProvider::class, BearerAuthentication::class);
        $this->app->singleton(SafeHttpDiagnostics::class, RedactedHttpDiagnostics::class);
        $this->app->singleton(SafeHttpProjector::class, ApiFailurePresentation::class);
        $this->app->singleton(ExceptionHandler::class, SafeLaravelExceptionHandler::class);

        $this->app->bind(AdminSessionAdmission::class, static function (Container $app, array $parameters): AdminSessionAdmission {
            $connection = $app->make(Connection::class);

            return new AdminSessionAdmission(
                $parameters['authentication'] ?? $app->make(AuthenticationContextProvider::class),
                new PostgresUsers($connection),
                new PostgresRefreshSessions($connection),
                new PostgresRoles($connection),
                new PostgresPermissions($connection),
                $app->make(Clock::class)
            );
        });
        $this->app->bind(AdminSessions::class, static function (Container $app): AdminSessions {
            $connection = $app->make(Connection::class);
            if ($connection->getDriverName() !== 'pgsql') {
                throw new RuntimeException('Admin session authority requires PostgreSQL.');
            }

            return new AdminSessions(
                $app->make(AdminSessionAdmission::class),
                new PostgresRefreshSessions($connection),
                $app->make(Clock::class),
                new LaravelTransactionalUnitOfWork($connection),
                $app->make(EventDispatcher::class),
                new PostgresAudit($connection),
                $app->bound(AdminSessionRequestAdmission::class) ? $app->make(AdminSessionRequestAdmission::class) : null
            );
        });

        $this->app->singleton(Authenticator::class, static function (Container $app): HmacAuthenticator {
            $config = $app->make('config');
            assert($config instanceof Config);

            return new HmacAuthenticator(
                self::requiredSecurityValue($config, 'fight.security.hmac.public', 'FIGHT_HMAC_PUBLIC'),
                self::requiredSecurityValue($config, 'fight.security.hmac.private', 'FIGHT_HMAC_PRIVATE'),
                (int) $config->get('fight.security.hmac.time_tolerance', 300)
            );
        });
        $this->app->singleton(RequestService::class, static function (Container $app): HmacRequestService {
            $config = $app->make('config');
            assert($config instanceof Config);

            return new HmacRequestService(
                self::requiredSecurityValue($config, 'fight.security.hmac.public', 'FIGHT_HMAC_PUBLIC'),
                self::requiredSecurityValue($config, 'fight.security.hmac.private', 'FIGHT_HMAC_PRIVATE')
            );
        });
        $this->app->singleton(TokenEncoder::class, static function (Container $app): JwtEncoder {
            $config = $app->make('config');
            assert($config instanceof Config);

            return new JwtEncoder(
                self::requiredSecurityValue($config, 'fight.security.jwt.secret', 'FIGHT_JWT_SECRET'),
                (string) $config->get('fight.security.jwt.algorithm', 'HS256')
            );
        });
        $this->app->singleton(TokenDecoder::class, static function (Container $app): JwtDecoder {
            $config = $app->make('config');
            assert($config instanceof Config);

            return new JwtDecoder(
                self::requiredSecurityValue($config, 'fight.security.jwt.secret', 'FIGHT_JWT_SECRET'),
                (string) $config->get('fight.security.jwt.algorithm', 'HS256')
            );
        });
    }

    /**
     * Rejects absent credentials without disclosing their values
     */
    private static function requiredSecurityValue(Config $config, string $key, string $environmentVariable): string
    {
        $value = $config->get($key);

        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException(sprintf('%s must be configured before resolving Fight security services.', $environmentVariable));
        }

        return $value;
    }
}
