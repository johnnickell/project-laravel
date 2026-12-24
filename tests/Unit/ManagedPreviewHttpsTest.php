<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Adapter\Http\ManagedPreviewHttps;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ManagedPreviewHttpsTest extends TestCase
{
    private const string HOST = 'task.local.example.test';
    private const string PEER = '192.0.2.23';
    private const string RECORD = '{"host":"task.local.example.test","relay_ip":"192.0.2.23","relay_dns":"4da207be8b39"}';

    public function test_current_relay_establishes_exact_https_origin(): void
    {
        $request = $this->request(self::HOST, self::PEER);
        $resolve = static fn (string $name): array | false => $name === '4da207be8b39.' ? [self::PEER] : false;

        ManagedPreviewHttps::apply($request, self::RECORD, $resolve);

        self::assertSame('https://'.self::HOST, $request->getSchemeAndHttpHost());
    }

    /** @param list<string>|false $addresses */
    #[DataProvider('unverifiedRequests')]
    public function test_unverified_requests_remain_http(string $host, string $peer, string $record, array | false $addresses): void
    {
        $request = $this->request($host, $peer);

        ManagedPreviewHttps::apply($request, $record, static fn (): array | false => $addresses);

        self::assertFalse($request->isSecure());
    }

    /** @return iterable<string, array{string, string, string, list<string>|false}> */
    public static function unverifiedRequests(): iterable
    {
        yield 'missing record' => [self::HOST, self::PEER, '', [self::PEER]];
        yield 'wrong host' => ['peer.local.example.test', self::PEER, self::RECORD, [self::PEER]];
        yield 'wrong socket peer' => [self::HOST, '192.0.2.24', self::RECORD, [self::PEER]];
        yield 'expired DNS name' => [self::HOST, self::PEER, self::RECORD, false];
        yield 'ambiguous DNS' => [self::HOST, self::PEER, self::RECORD, [self::PEER, '192.0.2.24']];
        yield 'non-instance DNS name' => [self::HOST, self::PEER, str_replace('4da207be8b39', 'api', self::RECORD), [self::PEER]];
    }

    private function request(string $host, string $peer): Request
    {
        return Request::create('http://'.$host.'/api/v1/auth/csrf', server: [
            'REMOTE_ADDR'            => $peer,
            'HTTP_X_FORWARDED_PROTO' => 'https'
        ]);
    }
}
