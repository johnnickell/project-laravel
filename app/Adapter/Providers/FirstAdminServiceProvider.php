<?php

declare(strict_types=1);

namespace App\Adapter\Providers;

use App\Adapter\Console\BootstrapInvitationCommand;
use App\Adapter\Console\BootstrapSuperAdminCommand;
use App\Adapter\Console\RecoverInvitationsCommand;
use App\Adapter\Mail\InvitationSecrets;
use App\Adapter\Mail\LaravelInvitationMail;
use App\Adapter\Persistence\Repository\EloquentActivationGrantRepository;
use App\Adapter\Persistence\Repository\EloquentAgentRepository;
use App\Adapter\Persistence\Repository\EloquentPermissionRepository;
use App\Adapter\Persistence\Repository\EloquentRoleRepository;
use App\Adapter\Persistence\Repository\EloquentUserRepository;
use App\Adapter\Persistence\Repository\PostgresAuditEvidenceRepository;
use App\Adapter\Persistence\Repository\PostgresBootstrapEvidenceRepository;
use App\Adapter\Queue\PrivateInvitationDelivery;
use App\Application\AccessControl\Bootstrap\FirstAdminProgress;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ExpireInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ResendInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\RetryInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\EventSubscriber\InvitationDeliverySubscriber;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\QueryHandler\FindInvitationDeliveryStatusHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\ActivationCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\InvitationDeliveryCipher;
use Fight\AccessControl\Application\AccessControl\Bootstrap\CommandHandler\BootstrapSuperAdminHandler;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryProvider;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\QueryHandler\PreviewManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\CommandHandler\RevokeSessionHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\QueryHandler\ListActiveSessionsHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\AssignRoleToUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\InvitePendingUserHandler;
use Fight\AccessControl\Application\AccessControl\User\QueryHandler\GetUserByIdHandler;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Messaging\Command\Sync\Routing\ServiceAwareCommandRouter;
use Fight\Common\Adapter\Messaging\Command\Sync\RoutingCommandBus;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Adapter\Messaging\Query\Routing\ServiceAwareQueryRouter;
use Fight\Common\Adapter\Messaging\Query\RoutingQueryBus;
use Fight\Common\Adapter\ServiceContainer\Laravel\MessagingServiceProvider;
use Fight\Common\Application\Messaging\Command\AsynchronousCommandBus;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\SupervisorCommandString;
use Laravel\Horizon\WorkerCommandString;

/**
 * Composes released package handlers with Laravel storage, queue and mail.
 */
final class FirstAdminServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        SupervisorCommandString::$command = 'exec @php scripts/artisan horizon:supervisor';
        WorkerCommandString::$command = 'exec @php scripts/artisan horizon:work';
    }

    public function register(): void
    {
        $this->app->register(MessagingServiceProvider::class);
        $this->app->bind(UserRepository::class, EloquentUserRepository::class);
        $this->app->bind(RoleRepository::class, EloquentRoleRepository::class);
        $this->app->bind(PermissionRepository::class, EloquentPermissionRepository::class);
        $this->app->bind(AgentRepository::class, EloquentAgentRepository::class);
        $this->app->bind(ActivationGrantRepository::class, EloquentActivationGrantRepository::class);
        $this->app->bind(AuditEvidenceRepository::class, PostgresAuditEvidenceRepository::class);
        $this->app->bind(BootstrapEvidenceRepository::class, PostgresBootstrapEvidenceRepository::class);
        $this->app->when(BootstrapSuperAdminHandler::class)->needs(ManagedPolicy::class)
            ->give(static fn (): ManagedPolicy => FirstAdminProgress::policy(RoleId::fromString(FirstAdminProgress::ROLE_ID)));
        $this->app->bind(ActivationCredentialGenerator::class, InvitationSecrets::class);
        $this->app->bind(InvitationDeliveryCipher::class, InvitationSecrets::class);
        $this->app->bind(CredentialDeliveryProvider::class, LaravelInvitationMail::class);

        $this->app->singleton(SynchronousCommandBus::class, static function (Application $app): RoutingCommandBus {
            $router = new ServiceAwareCommandRouter($app);
            $handlers = [
                InvitePendingUserHandler::class,
                AssignRoleToUserHandler::class,
                RevokeSessionHandler::class
            ];
            foreach ($handlers as $handler) {
                $app->bind($handler);
                $router->registerHandler($handler::commandRegistration(), $handler);
            }
            foreach ([DeliverUserInvitationHandler::class, ExpireInvitationDeliveryHandler::class] as $handler) {
                $name = $handler::commandRegistration();
                $app->bind($name, static fn (Application $app): PrivateInvitationDelivery => new PrivateInvitationDelivery($app->make($handler)));
                $router->registerHandler($name, $name);
            }

            return new RoutingCommandBus($router);
        });
        $this->app->alias(SynchronousCommandBus::class, CommandBus::class);

        // Keep bootstrap operations out of the general bus used by Laravel's queue worker.
        $this->app->when([BootstrapSuperAdminCommand::class, BootstrapInvitationCommand::class])
            ->needs(SynchronousCommandBus::class)->give(static function (Application $app): RoutingCommandBus {
                $router = new ServiceAwareCommandRouter($app);
                foreach ([BootstrapSuperAdminHandler::class, RetryInvitationDeliveryHandler::class, ResendInvitationDeliveryHandler::class] as $handler) {
                    $app->bind($handler);
                    $router->registerHandler($handler::commandRegistration(), $handler);
                }

                return new RoutingCommandBus($router);
            });
        $this->app->singleton(QueryBus::class, static function (Application $app): RoutingQueryBus {
            $router = new ServiceAwareQueryRouter($app);
            foreach ([PreviewManagedPolicyHandler::class, FindInvitationDeliveryStatusHandler::class, ListActiveSessionsHandler::class, GetUserByIdHandler::class] as $handler) {
                $app->bind($handler);
                $router->registerHandler($handler::queryRegistration(), $handler);
            }

            return new RoutingQueryBus($router);
        });
        $this->app->singleton(EventDispatcher::class, static function (Application $app): SimpleEventDispatcher {
            $events = new SimpleEventDispatcher();
            $events->register(new InvitationDeliverySubscriber($app->make(AsynchronousCommandBus::class)));

            return $events;
        });
        $this->commands([BootstrapSuperAdminCommand::class, BootstrapInvitationCommand::class, RecoverInvitationsCommand::class]);
    }
}
