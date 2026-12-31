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
use Closure;
use DateInterval;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Authentication\TokenIssuer;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Application\Validation\Data\ApplicationData;
use Fight\Common\Domain\Value\Internet\EmailAddress;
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
    private const string EMAIL = 'member@example.test';
    private const string PASSWORD = ' fixture pass ';
    private const string USER = '90de0733-8566-4fb6-8fd9-ac39d6cb1f4a';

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
            $this->expectException(InvalidInput::class);
            self::validate($request, $action, $container->make($action)->handle(...), $budget, $limit);
        } finally {
            File::clearResolvedInstance('files');
            File::setFacadeApplication($previousFacade);
            Container::setInstance($previous);
        }
    }

    #[TestWith([LoginAction::class, 'login', 'login', '30'])]
    #[TestWith([ActivateInvitationAction::class, 'activate', 'activation', '15'])]
    public function test_admitted_fields_reach_the_action_and_its_result_reaches_the_client(
        string $action,
        string $path,
        string $budget,
        string $limit
    ): void {
        $login = $action === LoginAction::class;
        $credential = str_repeat('ab', 32);
        $fields = $login ? ['email' => self::EMAIL, 'password' => self::PASSWORD, 'remember' => true] : [
            'user_id'               => self::USER,
            'credential'            => $credential,
            'password'              => self::PASSWORD,
            'password_confirmation' => self::PASSWORD
        ];
        [$container, $request] = $this->entry(
            $path,
            $budget,
            self::createStub(ExceptionHandler::class),
            content: json_encode($fields, JSON_THROW_ON_ERROR),
            hits: (int) $limit
        );
        $this->bindAuthenticationPorts($container, $login, $credential);
        $controller = $container->make($action);
        $previous = Container::getInstance();
        Container::setInstance($container);
        try {
            $response = self::validate(
                $request,
                $action,
                static function (Request $request) use ($fields, $controller): Response {
                    self::assertSame($fields, $request->attributes->get(ApplicationData::class)->toArray());

                    return $controller->handle($request);
                },
                $budget,
                $limit
            );
        } finally {
            Container::setInstance($previous);
        }

        self::assertFalse($request->attributes->has(ApplicationData::class));
        self::assertSame(['status' => 'success', 'data' => [
            'access_token' => 'fixture.access.token',
            'issued_at'    => 1800000000,
            'expires_at'   => 1800000900
        ]], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($login, $response->headers->getCookies()[0]->getExpiresTime() > 0);
    }

    private function bindAuthenticationPorts(Container $container, bool $login, string $credential): void
    {
        $now = $container->make(Clock::class)->now();
        $hash = $container->make(PasswordHash::class);
        $user = User::invite(UserId::fromString(self::USER), EmailAddress::fromString(self::EMAIL), $now);
        $users = self::createMock(UserRepository::class);
        $users->method('replaceAuthenticationAuthorityAndAddRefreshSession')->willReturn(true);
        if ($login) {
            $user->activate($hash, $now);
            $users->expects(self::once())->method('getByEmail')
                ->with(EmailAddress::fromString(self::EMAIL))->willReturn($user);
            $validator = self::createMock(PasswordValidator::class);
            $validator->expects(self::once())->method('validate')
                ->with(self::PASSWORD, $hash->toString())->willReturn(true);
            $container->instance(PasswordValidator::class, $validator);
            $throttle = self::createStub(LoginThrottle::class);
            $throttle->method('allows')->willReturn(true);
            $container->instance(LoginThrottle::class, $throttle);
        } else {
            $users->expects(self::once())->method('getById')->with(UserId::fromString(self::USER))->willReturn($user);
            $grant = ActivationGrant::issue(
                ActivationOrigin::PRIVATE_INVITATION,
                $user->getId(),
                ActivationCredential::fromString($credential),
                $now,
                $now->modify('+1 day'),
                $user->getEmail(),
                'test-material'
            );
            $grants = self::createStub(ActivationGrantRepository::class);
            $grants->method('getLatestByUserId')->willReturn($grant);
            $grants->method('replace')->willReturn(true);
            $container->instance(ActivationGrantRepository::class, $grants);
            $hasher = self::createMock(PasswordHasher::class);
            $hasher->expects(self::once())->method('hash')->with(self::PASSWORD)->willReturn($hash->toString());
            $container->instance(PasswordHasher::class, $hasher);
        }
        $this->bindInMemoryTransaction($container);
        $generator = self::createStub(RefreshCredentialGenerator::class);
        $generator->method('generate')->willReturn(RefreshCredential::fromString(str_repeat('cd', 32)));
        $encoder = self::createStub(TokenEncoder::class);
        $encoder->method('encode')->willReturn('fixture.access.token');
        $container->instance(UserRepository::class, $users);
        $container->instance(RefreshCredentialGenerator::class, $generator);
        $container->instance(TokenEncoder::class, $encoder);
    }

    public function test_activation_translates_an_unavailable_invitation_to_a_generic_conflict(): void
    {
        [$container, $request] = $this->entry(
            'activate',
            'activation',
            self::createStub(ExceptionHandler::class),
            hits: null
        );
        $this->bindInMemoryTransaction($container);
        $users = self::createMock(UserRepository::class);
        $users->expects(self::once())->method('getById')->with(UserId::fromString(self::USER))->willReturn(null);
        $container->instance(UserRepository::class, $users);
        $request->attributes->set(ApplicationData::class, new ApplicationData([
            'user_id'    => self::USER,
            'credential' => str_repeat('ab', 32),
            'password'   => self::PASSWORD
        ]));

        $this->expectException(StateConflict::class);
        $container->make(ActivateInvitationAction::class)->handle($request);
    }

    #[TestWith(['logout', LogoutAction::class])]
    #[TestWith(['refresh', RefreshAction::class])]
    public function test_unknown_session_credential_preserves_the_refusal_and_retires_browser_state(
        string $path,
        string $action
    ): void {
        $failure = new JsonResponse(['status' => 'fail'], 401, ['WWW-Authenticate' => 'Bearer']);
        $errors = self::createMock(ExceptionHandler::class);
        [$container, $request] = $this->entry($path, $path, $errors);
        $this->bindInMemoryTransaction($container);
        $credential = RefreshCredential::fromString(str_repeat('ab', 32));
        $request->headers->set('Cookie', '__Secure-fight_laravel_refresh='.$credential->toString());
        $sessions = self::createMock(RefreshSessionRepository::class);
        $sessions->expects(self::once())->method('getByCredential')->with($credential)->willReturn(null);
        $sessions->expects(self::never())->method('replace');
        $container->instance(RefreshSessionRepository::class, $sessions);
        $errors->expects(self::once())->method('render')
            ->with($request, self::isInstanceOf(AuthenticationRequired::class))->willReturn($failure);

        $response = $container->make($action)->handle($request);

        self::assertSame($failure, $response);
        self::assertRetiredBrowserState($response);
    }

    public function test_refresh_presents_the_new_access_token_and_rotated_cookie(): void
    {
        [$container, $request] = $this->entry('refresh', 'refresh', self::createStub(ExceptionHandler::class));
        $this->bindInMemoryTransaction($container);
        $now = $container->make(Clock::class)->now();
        $user = User::invite(UserId::fromString(self::USER), EmailAddress::fromString(self::EMAIL), $now);
        $user->activate($container->make(PasswordHash::class), $now);
        $credential = RefreshCredential::fromString(str_repeat('ab', 32));
        $rotated = RefreshCredential::fromString(str_repeat('cd', 32));
        $request->headers->set('Cookie', '__Secure-fight_laravel_refresh='.$credential->toString());
        $encoder = self::createStub(TokenEncoder::class);
        $encoder->method('encode')->willReturn('renewed.access.token');
        $container->instance(TokenEncoder::class, $encoder);
        $session = $container->make(TokenIssuer::class)->startSession(
            $user,
            $credential,
            $now->modify('-1 minute'),
            false
        );
        $sessions = self::createStub(RefreshSessionRepository::class);
        $sessions->method('getByCredential')->willReturnCallback(
            static fn (RefreshCredential $presented) => $session->matchesCredential($presented) ? $session : null
        );
        $sessions->method('replace')->willReturn(true);
        $users = self::createStub(UserRepository::class);
        $users->method('getById')->willReturn($user);
        $generator = self::createStub(RefreshCredentialGenerator::class);
        $generator->method('generate')->willReturn($rotated);
        $container->instance(RefreshSessionRepository::class, $sessions);
        $container->instance(UserRepository::class, $users);
        $container->instance(RefreshCredentialGenerator::class, $generator);

        $response = $container->make(RefreshAction::class)->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            'renewed.access.token',
            json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['access_token']
        );
        [$cookie] = $response->headers->getCookies();
        self::assertSame('__Secure-fight_laravel_refresh', $cookie->getName());
        self::assertSame($rotated->toString(), $cookie->getValue());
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

        $logout = $container->make(LogoutAction::class);
        $previous = Container::getInstance();
        Container::setInstance($container);
        try {
            $response = self::validate(
                $request,
                LogoutAction::class,
                static function (Request $request) use ($logout): Response {
                    self::assertSame([], $request->attributes->get(ApplicationData::class)->toArray());

                    return $logout->handle($request);
                }
            );
        } finally {
            Container::setInstance($previous);
        }

        self::assertFalse($request->attributes->has(ApplicationData::class));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"success","data":null}', $response->getContent());
        self::assertRetiredBrowserState($response);
    }

    /** @param Closure(Request): Response $next */
    private static function validate(
        Request $request,
        string $action,
        Closure $next,
        ?string $budget = null,
        string $limit = '0'
    ): Response {
        $controller = $action.'@handle';
        $route = new Route('POST', $request->getPathInfo(), ['uses' => $controller, 'controller' => $controller]);
        $request->setRouteResolver(static fn (): Route => $route);

        return new ValidateInput()->handle($request, $next, 'account', $budget, $limit);
    }

    /** @return array{Container, Request} */
    private function entry(
        string $path,
        string $budget,
        ExceptionHandler $errors,
        ?Container $container = null,
        string $content = '{}',
        ?int $hits = 1
    ): array {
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
        ], content: $content);

        $limiter = self::createMock(RateLimiter::class);
        if ($hits === null) {
            $limiter->expects(self::never())->method('hit');
        } else {
            $limiter->expects(self::once())->method('hit')
                ->with('account:'.$budget.':'.hash('sha256', '192.0.2.1'), 900)->willReturn($hits);
        }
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

    private function bindInMemoryTransaction(Container $container): void
    {
        $transaction = self::createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $work): mixed => $work());
        $container->instance(TransactionalUnitOfWork::class, $transaction);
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
