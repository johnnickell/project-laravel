<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Providers\FightServiceProvider;
use Fight\Common\Adapter\Auth\Hmac\HmacAuthenticator;
use Fight\Common\Adapter\Auth\Hmac\HmacRequestService;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Application\Auth\Authenticator;
use Fight\Common\Application\Auth\RequestService;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FightServiceProviderTest extends TestCase
{
    #[TestWith([Authenticator::class, HmacAuthenticator::class])]
    #[TestWith([RequestService::class, HmacRequestService::class])]
    #[TestWith([TokenEncoder::class, JwtEncoder::class])]
    #[TestWith([TokenDecoder::class, JwtDecoder::class])]
    public function test_configured_security_services_resolve_without_booting_the_kernel(string $contract, string $implementation): void
    {
        $config = new Repository([
            'fight' => ['security' => [
                'hmac' => ['public' => 'unit-client', 'private' => str_repeat('c', 64)],
                'jwt'  => ['secret' => str_repeat('b', 64)]
            ]]
        ]);
        $app = new Application();
        $app->instance('config', $config);
        new FightServiceProvider($app)->register();

        self::assertInstanceOf($implementation, $app->make($contract));
    }

    public function test_provider_refuses_blank_credentials_without_booting_the_kernel(): void
    {
        $app = new Application();
        $app->instance('config', new Repository(['fight.security.jwt.secret' => '   ']));
        new FightServiceProvider($app)->register();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('FIGHT_JWT_SECRET must be configured before resolving Fight security services.');

        $app->make(TokenEncoder::class);
    }
}
