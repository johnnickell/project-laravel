<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\Middleware\Web\LocalHorizonAdmission;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class LocalHorizonAdmissionTest extends TestCase
{
    public function test_admits_https_from_the_dedicated_gateway_in_local_environment(): void
    {
        $request = Request::create('https://horizon.local.example.dev/horizon', server: ['FIGHT_HORIZON' => '1']);
        $response = new Response();

        self::assertSame($response, $this->admission(true)->handle($request, static fn (): Response => $response));
    }

    #[DataProvider('deniedRequests')]
    public function test_denies_other_request_paths(bool $local, string $scheme, array $server): void
    {
        $request = Request::create($scheme.'://horizon.local.example.dev/horizon', server: $server);

        $this->expectException(AccessDeniedHttpException::class);
        $this->admission($local)->handle($request, static fn (): Response => new Response());
    }

    public static function deniedRequests(): iterable
    {
        yield 'app request even with a matching Host and assertion header' => [true, 'https', ['HTTP_FIGHT_HORIZON' => '1']];
        yield 'no cleartext' => [true, 'http', ['FIGHT_HORIZON' => '1']];
        yield 'no production admission' => [false, 'https', ['FIGHT_HORIZON' => '1']];
    }

    private function admission(bool $local): LocalHorizonAdmission
    {
        $app = $this->createStub(Application::class);
        $app->method('environment')->willReturn($local);

        return new LocalHorizonAdmission($app);
    }
}
