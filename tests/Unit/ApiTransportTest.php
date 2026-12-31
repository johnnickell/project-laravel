<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Clock\SystemClock;
use App\Adapter\Http\Error\ApiFailurePresentation;
use App\Adapter\Http\Error\RedactedHttpDiagnostics;
use App\Adapter\Http\Middleware\Api\V1\ApiTransport;
use DateTimeImmutable;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ApiTransportTest extends TestCase
{
    private const array PUBLIC_FIELDS = [
        'password_confirmation' => [
            'client_field' => 'password_confirmation',
            'rules'        => [['message' => 'The passwords must match.']]
        ]
    ];

    public function test_html_request_does_not_inherit_api_negotiation_or_headers(): void
    {
        $request = Request::create('/');
        $pipe = new ApiTransport(new Repository(), self::createStub(ExceptionHandler::class));

        $response = $pipe->handle($request, static fn (): Response => new Response('<html>'));

        self::assertFalse($request->expectsJson());
        self::assertFalse($response->headers->has('X-Correlation-ID'));
        self::assertSame('<html>', $response->getContent());
    }

    public function test_same_origin_api_uses_json_and_a_fresh_correlation_id_without_storage(): void
    {
        $request = Request::create('https://app.example.test/api/v1/users/example/sessions');
        $request->headers->set('Origin', 'https://app.example.test');
        $request->headers->set('Sec-Fetch-Site', 'same-origin');
        $request->headers->set('X-Correlation-ID', 'untrusted');
        $pipe = new ApiTransport(new Repository(['app' => ['url' => 'https://app.example.test']]), self::createStub(ExceptionHandler::class));

        $response = $pipe->handle($request, static function (Request $request): Response {
            self::assertTrue($request->expectsJson());

            return new Response();
        });

        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue(Str::isUuid($response->headers->get('X-Correlation-ID')));
        self::assertSame($request->attributes->get(ApiTransport::CORRELATION), $response->headers->get('X-Correlation-ID'));
    }

    public function test_cross_origin_request_stops_before_dispatch_even_with_no_browser_session_cookie(): void
    {
        $request = Request::create('https://app.example.test/api/v1/users/example/sessions');
        $request->headers->set('Origin', 'https://other.example.test');
        $handler = self::createMock(ExceptionHandler::class);
        $handler->expects($this->once())->method('render')->with($request, self::isInstanceOf(AccessDeniedHttpException::class))
            ->willReturn(new Response(status: 403));
        $pipe = new ApiTransport(new Repository(['app' => ['url' => 'https://app.example.test']]), $handler);

        $response = $pipe->handle($request, static fn () => self::fail('The origin was accepted.'));

        self::assertSame(403, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_api_post_cannot_use_method_override_to_enter_the_delete_route(): void
    {
        $request = Request::create('/api/v1/users/example/sessions/session', 'POST');
        $request->headers->set('X-HTTP-Method-Override', 'DELETE');
        $handler = self::createMock(ExceptionHandler::class);
        $handler->expects($this->once())->method('render')->with($request, self::isInstanceOf(BadRequestHttpException::class))
            ->willReturn(new Response(status: 400));
        $pipe = new ApiTransport(new Repository(), $handler);

        self::assertSame(400, $pipe->handle($request, static fn () => self::fail('The override was accepted.'))->getStatusCode());
    }

    public function test_only_authentication_refusal_selects_the_bearer_challenge(): void
    {
        $projector = new ApiFailurePresentation();

        self::assertSame('Bearer', $projector->project(new AuthenticationRequired(), 401)?->metadata()?->challenge());
        self::assertNull($projector->project(new RuntimeException('private failure'), 500));
    }

    public function test_public_validation_failure_projects_the_exact_allowed_text_at_its_body_field(): void
    {
        $failure = ValidationException::fromErrors(['password_confirmation' => ['The passwords must match.']]);
        $public = ApiFailurePresentation::formFailure(self::PUBLIC_FIELDS, $failure);

        self::assertSame([
            'fields' => ['body.password_confirmation' => ['The passwords must match.']]
        ], new ApiFailurePresentation()->project($public, 400)?->data());
    }

    #[TestWith(['password_confirmation', 'The passwords must match'])]
    #[TestWith(['credential', 'The passwords must match.'])]
    public function test_mixed_public_and_unpublished_field_errors_fall_back_to_generic_invalid_input(
        string $field,
        string $message
    ): void {
        $errors = ['password_confirmation' => ['The passwords must match.']];
        $errors[$field][] = $message;
        $failure = ApiFailurePresentation::formFailure(self::PUBLIC_FIELDS, ValidationException::fromErrors($errors));

        self::assertInstanceOf(InvalidInput::class, $failure);
        self::assertNull(new ApiFailurePresentation()->project($failure, 400));
    }

    public function test_diagnostics_share_only_the_server_correlation_never_the_failure(): void
    {
        $request = Request::create('/');
        $id = Str::uuid()->toString();
        $request->attributes->set(ApiTransport::CORRELATION, $id);
        $container = new Container();
        $container->instance('request', $request);
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('notice')->with('Request processing failed.', ['correlation_id' => $id]);

        new RedactedHttpDiagnostics($container, $logger)->report(new RuntimeException('private failure'));
    }

    public function test_clock_uses_utc_at_invocation(): void
    {
        $before = new DateTimeImmutable();
        $now = new SystemClock()->now();

        self::assertTrue($before <= $now && $now <= new DateTimeImmutable());
        self::assertSame('UTC', $now->getTimezone()->getName());
    }
}
