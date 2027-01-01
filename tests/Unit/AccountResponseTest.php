<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Action\Api\V1\Auth\CsrfBootstrapAction;
use App\Adapter\Http\Action\Api\V1\Validations\AccountFormAction;
use App\Adapter\Http\Authentication\Api\V1\AccountAttempts;
use App\Adapter\Http\Authentication\Api\V1\AccountTransport;
use App\Adapter\Http\Middleware\Api\V1\ApiTransport;
use App\Adapter\Http\Responder\Api\V1\Auth\ActivateInvitationResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\CsrfBootstrapResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\LoginResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\LogoutResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\RefreshResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\SessionResponse;
use App\Adapter\Http\Responder\Api\V1\Validations\AccountFormResponder;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Security\AccessToken;
use Fight\AccessControl\Application\AccessControl\User\Security\RefreshResult;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse as LaravelJsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class AccountResponseTest extends TestCase
{
    private const string NONCE = '__Secure-fight_laravel_csrf';

    private const string REFRESH = '__Secure-fight_laravel_refresh';

    private const string SCHEMA_APP_PATH = '/application';

    #[TestWith([LoginResponder::class, true, true])]
    #[TestWith([ActivateInvitationResponder::class, false, true])]
    #[TestWith([RefreshResponder::class, true, false])]
    public function test_session_responses_only_publish_access_in_json_and_set_scoped_cookies(
        string $responder,
        bool $remembered,
        bool $rotatesNonce
    ): void {
        $tokens = new TokenSet(
            UserId::generate(),
            RefreshSessionId::generate(),
            RefreshCredential::fromString(str_repeat('ab', 32)),
            new DateTimeImmutable('@1800003600'),
            $remembered,
            AccessToken::fromString('fixture.access.token'),
            new DateTimeImmutable('@1800000900')
        );

        $presenter = new $responder($this->sessionResponse(self::createStub(ExceptionHandler::class)));
        if ($presenter instanceof RefreshResponder) {
            $response = $presenter->respond(RefreshResult::rotated($tokens));
        } else {
            $response = $presenter->respond($tokens);
        }

        self::assertSame(['status' => 'success', 'data' => [
            'access_token' => 'fixture.access.token',
            'issued_at'    => 1800000000,
            'expires_at'   => 1800000900
        ]], $response->getData(true));
        $cookies = $response->headers->getCookies();
        self::assertSame($rotatesNonce ? [self::REFRESH, self::NONCE] : [self::REFRESH], array_map(
            static fn (Cookie $cookie): string => $cookie->getName(),
            $cookies
        ));
        self::assertSame($remembered ? 1800003600 : 0, $cookies[0]->getExpiresTime());
        self::assertSame(str_repeat('ab', 32), $cookies[0]->getValue());
        foreach ($cookies as $cookie) {
            self::assertSame('/api/v1/auth', $cookie->getPath());
            self::assertNull($cookie->getDomain());
            self::assertTrue($cookie->isSecure());
            self::assertTrue($cookie->isHttpOnly());
            self::assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        }
    }

    public function test_logout_retires_both_browser_cookies(): void
    {
        $response = new LogoutResponder($this->sessionResponse(self::createStub(ExceptionHandler::class)))->respond(Request::create('/'));

        self::assertSame(['status' => 'success', 'data' => null], $response->getData(true));
        self::assertRetiredCookies($response->headers);
    }

    public function test_refresh_conflict_throws_instead_of_issuing_or_retiring_cookies(): void
    {
        $responder = new RefreshResponder($this->sessionResponse(self::createStub(ExceptionHandler::class)));

        $this->expectException(StateConflict::class);
        $responder->respond(RefreshResult::conflict());
    }

    public function test_terminal_refresh_retires_cookies_without_replacing_the_safe_error(): void
    {
        $request = Request::create('/');
        $failure = new AuthenticationRequired();
        $safeError = new JsonResponse(['status' => 'error'], 401);
        $errors = self::createMock(ExceptionHandler::class);
        $errors->expects(self::once())->method('render')->with(self::identicalTo($request), self::identicalTo($failure))
            ->willReturn($safeError);

        $response = new RefreshResponder($this->sessionResponse($errors))->terminal($request, $failure);

        self::assertSame($safeError, $response);
        self::assertRetiredCookies($response->headers);
    }

    public function test_account_transport_keeps_the_json_response_and_scoped_cookies_without_storage(): void
    {
        $request = Request::create('https://workspace.example.test/api/v1/auth/refresh', 'POST');
        $pipe = new ApiTransport(new Repository(), self::createStub(ExceptionHandler::class));
        $original = new LaravelJsonResponse(['status' => 'fail'], 401, [
            'WWW-Authenticate' => 'Bearer',
            'Cache-Control'    => 'private, max-age=60'
        ]);
        $original->setProtocolVersion('2.0');
        $nonce = Cookie::create(self::NONCE, 'fixture-nonce', 0, '/api/v1/auth', null, true, true, true, Cookie::SAMESITE_STRICT);
        $retired = Cookie::create(self::REFRESH, null, 1, '/api/v1/auth', null, true, true, true, Cookie::SAMESITE_STRICT);
        $original->headers->setCookie($nonce);
        $original->headers->setCookie($retired);

        $response = $pipe->handle($request, static fn (): LaravelJsonResponse => $original);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('{"status":"fail"}', $response->getContent());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        self::assertSame('no-store', $response->headers->get('Cache-Control'));
        $correlation = $response->headers->get('X-Correlation-ID');
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $correlation);
        self::assertSame($request->attributes->get(ApiTransport::CORRELATION), $correlation);
        self::assertSame([$nonce, $retired], $response->headers->getCookies());
    }

    public function test_csrf_presentation_does_not_send_a_cookie_when_the_nonce_is_unchanged(): void
    {
        $proof = ['proof' => 'fixture-proof', 'expires_at' => 1800000900];
        $responder = new CsrfBootstrapResponder();
        $nonce = Cookie::create(self::NONCE, 'fixture-nonce');

        $response = $responder->respond($proof, $nonce);

        self::assertSame(['status' => 'success', 'data' => $proof], $response->getData(true));
        self::assertSame([$nonce], $response->headers->getCookies());
        self::assertSame([], $responder->respond($proof, null)->headers->getCookies());
    }

    public function test_bootstrap_action_returns_the_proof_and_its_nonce_for_a_new_browser(): void
    {
        $limiter = self::createMock(RateLimiter::class);
        $limiter->expects(self::once())->method('hit')->with(self::stringStartsWith('account:csrf:'), 900)->willReturn(1);
        $clock = self::createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@1800000000'));
        $action = new CsrfBootstrapAction(self::transport($clock), new AccountAttempts($limiter), new CsrfBootstrapResponder());

        $response = $action->handle(Request::create('https://workspace.example.test/api/v1/auth/csrf'));

        self::assertSame(1800000900, $response->getData(true)['data']['expires_at']);
        self::assertStringStartsWith('1800000900.', $response->getData(true)['data']['proof']);
        self::assertSame(self::NONCE, $response->headers->getCookies()[0]->getName());
    }

    public function test_form_action_requires_an_admitted_read_before_resolving_the_form(): void
    {
        $action = new AccountFormAction(self::transport(self::createStub(Clock::class)), new AccountFormResponder());
        $request = Request::create(
            'https://workspace.example.test/api/v1/validations/Login',
            server: ['CONTENT_TYPE' => 'application/json']
        );

        $this->expectException(InvalidInput::class);
        $action->handle($request, 'Login');
    }

    public function test_form_action_delegates_the_requested_name_without_normalizing_it(): void
    {
        $action = new AccountFormAction(self::transport(self::createStub(Clock::class)), new AccountFormResponder());
        $request = Request::create('https://workspace.example.test/api/v1/validations/Login');

        $this->expectException(ResourceNotFound::class);
        $action->handle($request, 'Login');
    }

    public function test_the_responder_returns_the_selected_forms_schema(): void
    {
        $schema = [
            'schema_version' => 1,
            'revision'       => str_repeat('a', 64),
            'form_name'      => 'invitation_activation',
            'fields'         => [
                'password'              => ['client_field' => 'password', 'rules' => []],
                'password_confirmation' => [
                    'client_field' => 'password_confirmation',
                    'rules'        => [[
                        'type'       => 'Same',
                        'args'       => ['password'],
                        'message'    => 'The passwords must match.',
                        'depends_on' => ['password']
                    ]]
                ]
            ]
        ];
        $path = self::SCHEMA_APP_PATH.'/resources/validations/invitation_activation.validations.json';
        $files = self::createMock(Filesystem::class);
        $files->expects(self::once())->method('isFile')->with($path)->willReturn(true);
        $files->expects(self::once())->method('json')->with($path, JSON_THROW_ON_ERROR)->willReturn($schema);

        self::withSchemaFilesystem($files, static function () use ($schema): void {
            $response = new AccountFormResponder()->respond('invitation_activation');

            self::assertSame(200, $response->getStatusCode());
            self::assertSame(['status' => 'success', 'data' => $schema], $response->getData(true));
        });
    }

    public function test_the_responder_does_not_read_json_for_a_missing_form(): void
    {
        $files = self::createMock(Filesystem::class);
        $files->expects(self::once())->method('isFile')
            ->with(self::SCHEMA_APP_PATH.'/resources/validations/password_change.validations.json')->willReturn(false);
        $files->expects(self::never())->method('json');

        $this->expectException(ResourceNotFound::class);
        self::withSchemaFilesystem($files, static function (): void {
            new AccountFormResponder()->respond('password_change');
        });
    }

    public function test_an_unrecognized_form_name_does_not_expose_validation_details(): void
    {
        $failure = ValidationException::fromErrors(['password' => ['The passwords must match.']]);

        self::assertInstanceOf(InvalidInput::class, new AccountFormResponder()->failure('Login', $failure));
    }

    private static function withSchemaFilesystem(Filesystem $files, callable $test): void
    {
        $previous = Container::getInstance();
        $previousFacade = File::getFacadeApplication();
        $app = new Application(self::SCHEMA_APP_PATH);
        $app->instance('files', $files);
        File::clearResolvedInstance('files');
        File::setFacadeApplication($app);
        try {
            $test();
        } finally {
            File::clearResolvedInstance('files');
            File::setFacadeApplication($previousFacade);
            Container::setInstance($previous);
        }
    }

    private function sessionResponse(ExceptionHandler $errors): SessionResponse
    {
        return new SessionResponse(self::transport(self::createStub(Clock::class)), $errors);
    }

    private static function transport(Clock $clock): AccountTransport
    {
        return new AccountTransport(new Repository([
            'app.url'             => 'https://workspace.example.test',
            'fight.security.csrf' => bin2hex(random_bytes(32))
        ]), $clock);
    }

    private static function assertRetiredCookies(ResponseHeaderBag $headers): void
    {
        $cookies = $headers->getCookies();
        self::assertSame([self::REFRESH, self::NONCE], array_map(static fn (Cookie $cookie): string => $cookie->getName(), $cookies));
        foreach ($cookies as $cookie) {
            self::assertTrue($cookie->isCleared());
            self::assertSame('/api/v1/auth', $cookie->getPath());
        }
    }
}
