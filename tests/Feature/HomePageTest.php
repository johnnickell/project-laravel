<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class HomePageTest extends TestCase
{
    public function test_the_home_page_renders_the_full_stack_foundation(): void
    {
        $response = $this->withoutVite()->get('/');

        $response->assertOk();
        $response->assertSee('Hello, Fight Laravel Starter');
        $response->assertSee('<title>Fight Laravel Starter</title>', false);
    }

    public function test_the_workspace_shell_is_only_for_html_page_reads(): void
    {
        $this->withoutVite();
        $html = ['Accept' => 'text/html'];
        $this->get('/account', $html)->assertOk()->assertSee('workspace-root')->assertHeaderMissing('Set-Cookie');
        $this->get('/unknown/page', $html)->assertOk()->assertSee('workspace-root');
        $this->getJson('/account')->assertNotFound()->assertDontSee('workspace-root');
        $this->postJson('/account')->assertStatus(405)->assertDontSee('workspace-root');
        foreach (['/api/v1/missing', '/%61pi/v1/missing', '/assets/missing', '/build/missing.css', '/up', '/horizon/missing'] as $path) {
            $this->get($path, $html)->assertDontSee('workspace-root');
        }
        $this->get('/api/v1/missing', $html)->assertNotFound()->assertJsonPath('status', 'fail');
    }
}
