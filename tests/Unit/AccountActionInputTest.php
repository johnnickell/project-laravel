<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Auth\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\V1\Auth\LoginAction;
use App\Adapter\Http\Action\Api\V1\Auth\LogoutAction;
use App\Adapter\Http\Action\Api\V1\Auth\RefreshAction;
use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Middleware\Api\V1\ValidateInput;
use DateInterval;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Illuminate\Cache\RateLimiter;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class AccountActionInputTest extends TestCase
{
    private const string ORIGIN = 'https://workspace.example.test';

    #[TestWith([LoginAction::class, 'login', 'login', '30'])]
    #[TestWith([ActivateInvitationAction::class, 'activate', 'activation', '15'])]
    public function test_an_admitted_attempt_uses_its_budget_but_missing_fields_do_not_reach_authentication(
        string $action,
        string $path,
        string $budget,
        string $limit
    ): void {
        $previous = Container::getInstance();
        $previousFacade = File::getFacadeApplication();
        $app = new Application(dirname(__DIR__, 2));
        $app->instance('files', new Filesystem());
        File::clearResolvedInstance('files');
        File::setFacadeApplication($app);
        try {
            [$container, $request] = $this->entry($path, $budget, self::createStub(ExceptionHandler::class), $app);
            $controller = $action.'@handle';
            $route = new Route('POST', $request->getPathInfo(), ['uses' => $controller, 'controller' => $controller]);
            $request->setRouteResolver(static fn (): Route => $route);

            $this->expectException(InvalidInput::class);
            new ValidateInput()->handle(
                $request,
                $container->make($action)->handle(...),
                'account',
                $budget,
                $limit
            );
        } finally {
            File::clearResolvedInstance('files');
            File::setFacadeApplication($previousFacade);
            Container::setInstance($previous);
        }
    }

    public function test_refresh_without_a_cookie_returns_the_safe_unauthenticated_response_and_retires_browser_state(): void
    {
        $failure = new JsonResponse(['status' => 'fail'], 401, ['WWW-Authenticate' => 'Bearer']);
        $errors = self::createMock(ExceptionHandler::class);
        [$container, $request] = $this->entry('refresh', 'refresh', $errors);
        $errors->expects(self::once())->method('render')->with($request, self::isInstanceOf(AuthenticationRequired::class))
            ->willReturn($failure);

        $response = $container->make(RefreshAction::class)->handle($request);

        self::assertSame($failure, $response);
        self::assertRetiredBrowserState($response);
    }

    public function test_logout_without_a_cookie_retires_browser_state_without_opening_a_session_transaction(): void
    {
        [$container, $request] = $this->entry('logout', 'logout', self::createStub(ExceptionHandler::class));

        $response = $container->make(LogoutAction::class)->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"success","data":null}', $response->getContent());
        self::assertRetiredBrowserState($response);
    }

    /** @return array{Container, Request} */
    private function entry(string $path, string $budget, ExceptionHandler $errors, ?Container $container = null): array
    {
        $container ??= new Container();
        $clock = self::createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@1800000000'));
        $transport = new AccountTransport(new Repository([
            'app.url'             => self::ORIGIN,
            'fight.security.csrf' => hash('sha256', self::class)
        ]), $clock);
        [$proof, $nonce] = $transport->bootstrap(Request::create(self::ORIGIN.'/api/v1/auth/csrf'));
        $request = Request::create(self::ORIGIN.'/api/v1/auth/'.$path, 'POST', server: [
            'REMOTE_ADDR'       => '192.0.2.1',
            'HTTP_ORIGIN'       => self::ORIGIN,
            'HTTP_X_CSRF_PROOF' => $proof['proof'],
            'HTTP_COOKIE'       => $nonce->getName().'='.$nonce->getValue(),
            'CONTENT_TYPE'      => 'application/json'
        ], content: '{}');

        $limiter = self::createMock(RateLimiter::class);
        $limiter->expects(self::once())->method('hit')->with('account:'.$budget.':'.hash('sha256', '192.0.2.1'), 900)->willReturn(1);
        $attempts = new AccountAttempts($limiter);
        $transaction = self::createMock(TransactionalUnitOfWork::class);
        $transaction->expects(self::never())->method('commitTransactional');
        $container->instance(AccountTransport::class, $transport);
        $container->instance(AccountAttempts::class, $attempts);
        $container->instance(LoginThrottle::class, $attempts);
        $container->instance(Clock::class, $clock);
        $container->instance(ExceptionHandler::class, $errors);
        $container->instance(TransactionalUnitOfWork::class, $transaction);
        $container->instance(AuthenticationTokenPolicy::class, AuthenticationTokenPolicy::starterDefaults(new DateInterval('PT5S')));
        $container->instance(PasswordHash::class, PasswordHash::fromString(password_hash('fixture', PASSWORD_BCRYPT, ['cost' => 4])));
        $ports = [
            ActivationGrantRepository::class, RefreshSessionRepository::class, UserRepository::class,
            PasswordHasher::class, PasswordValidator::class, TokenEncoder::class,
            RefreshCredentialGenerator::class, EventDispatcher::class
        ];
        foreach ($ports as $port) {
            $container->instance($port, self::createStub($port));
        }

        return [$container, $request];
    }

    private static function assertRetiredBrowserState(Response $response): void
    {
        $cookies = $response->headers->getCookies();
        self::assertSame(['__Secure-fight_laravel_refresh', '__Secure-fight_laravel_csrf'], array_map(
            static fn (Cookie $cookie): string => $cookie->getName(),
            $cookies
        ));
        foreach ($cookies as $cookie) {
            self::assertTrue($cookie->isCleared());
        }
    }
}
