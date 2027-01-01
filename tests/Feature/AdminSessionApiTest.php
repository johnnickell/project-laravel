<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AdminSessionApiTest extends TestCase
{
    public function test_browser_cross_origin_is_refused_without_cors_or_cookie_headers(): void
    {
        $this->app['config']->set('app.url', 'https://app.example.test');
        $this->get('/api/v1/users/not-a-user/sessions', ['Origin' => 'https://other.example.test'])
            ->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin')->assertHeaderMissing('Set-Cookie')
            ->assertExactJson(['status' => 'fail', 'data' => ['message' => 'Permission denied.']]);
    }

    #[TestWith(['POST', '/api/v1/invitations?email=invalid'])]
    #[TestWith(['GET', '/api/v1/users/not-a-user/sessions?page=invalid'])]
    #[TestWith(['DELETE', '/api/v1/users/not-a-user/sessions/not-a-session'])]
    public function test_missing_bearer_is_denied_before_input_and_does_not_render_html(string $method, string $uri): void
    {
        $this->call($method, $uri, server: ['HTTP_ACCEPT' => 'text/html'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['status' => 'fail', 'data' => ['message' => 'Authentication required.']]);
    }
}
