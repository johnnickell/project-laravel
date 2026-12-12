<?php

declare(strict_types=1);

namespace App\Adapter\Providers;

use App\Adapter\Clock\SystemClock;
use App\Adapter\Http\Authentication\Api\V1\BearerAuthentication;
use App\Adapter\Http\Error\ApiFailurePresentation;
use App\Adapter\Http\Error\RedactedHttpDiagnostics;
use App\Adapter\Http\Middleware\Api\V1\Users\Sessions\AdminSessionRequestAdmission;
use App\Adapter\Persistence\Repository\EloquentRefreshSessionRepository;
use App\Application\AccessControl\Admission\RefreshSession\AdminSessionAdmission;
use App\Application\AccessControl\Admission\RefreshSession\AdmittedSessionOperation;
use App\Application\AccessControl\Admission\RefreshSession\SessionOperationAuthorization;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\SecurityContext;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\QueryHandler\ListActiveSessionsHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionAdministrationAuthorization;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Auth\Hmac\HmacAuthenticator;
use Fight\Common\Adapter\Auth\Hmac\HmacRequestService;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpProjector;
use Fight\Common\Adapter\Http\Laravel\SafeLaravelExceptionHandler;
use Fight\Common\Adapter\ServiceContainer\Laravel\PersistenceServiceProvider;
use Fight\Common\Application\Auth\Authenticator;
use Fight\Common\Application\Auth\RequestService;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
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
        $this->app->scoped(AdmittedSessionOperation::class);
        $this->app->bind(RefreshSessionRepository::class, EloquentRefreshSessionRepository::class);
        $this->app->bindIf(AuthenticationContextProvider::class, BearerAuthentication::class);
        $this->app->singleton(SafeHttpDiagnostics::class, RedactedHttpDiagnostics::class);
        $this->app->singleton(SafeHttpProjector::class, ApiFailurePresentation::class);
        $this->app->singleton(ExceptionHandler::class, SafeLaravelExceptionHandler::class);

        $this->app->scoped(AdminSessionAdmission::class, static fn (Container $app, array $parameters): AdminSessionAdmission => new AdminSessionAdmission(
            $parameters['authentication'] ?? $app->make(AuthenticationContextProvider::class),
            $app->make(UserRepository::class),
            $app->make(RefreshSessionRepository::class),
            $app->make(RoleRepository::class),
            $app->make(PermissionRepository::class),
            $app->make(Clock::class),
            static fn (UserId $target, RefreshSessionId $session): SecurityContext => $app->make(AdminSessionRequestAdmission::class)
                ->takeRevocation($app->make(Request::class), $target, $session)
        ));
        foreach ([ListActiveSessionsHandler::class => ListActiveSessions::class, RevokeSessionHandler::class => RevokeSession::class] as $handler => $operation) {
            $this->app->when($handler)->needs(SessionAdministrationAuthorization::class)
                ->give(static function (Container $app) use ($operation): SessionOperationAuthorization {
                    if ($app->make(Connection::class)->getDriverName() !== 'pgsql') {
                        throw new RuntimeException('Admin session authority requires PostgreSQL.');
                    }

                    return new SessionOperationAuthorization($app->make(AdmittedSessionOperation::class), $operation);
                });
        }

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
