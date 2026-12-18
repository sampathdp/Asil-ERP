<?php

namespace Tests\Feature;

use App\Modules\AccessControl\Enums\SystemRole;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ApiConventionsTest extends TestCase
{
    #[Test]
    public function every_response_carries_a_correlation_id_and_security_headers(): void
    {
        $this->getJson('/api/v1/health/live')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy')
            ->assertHeader('X-Request-Id');
    }

    #[Test]
    public function a_well_formed_incoming_request_id_is_propagated(): void
    {
        $this->getJson('/api/v1/health/live', ['X-Request-Id' => 'frontend-req-12345678'])
            ->assertHeader('X-Request-Id', 'frontend-req-12345678');

        $this->getJson('/api/v1/health/live', ['X-Request-Id' => "bad\nheader"])
            ->assertHeader('X-Request-Id');
    }

    #[Test]
    public function errors_use_the_standard_envelope(): void
    {
        $this->getJson('/api/v1/does-not-exist')
            ->assertStatus(404)
            ->assertJsonStructure(['success', 'message', 'code', 'correlation_id'])
            ->assertJsonPath('success', false);

        $this->deleteJson('/api/v1/health/live')
            ->assertStatus(405)
            ->assertJsonPath('code', 'METHOD_NOT_ALLOWED');
    }

    #[Test]
    public function unversioned_api_paths_do_not_exist(): void
    {
        $this->getJson('/api/auth/me')->assertStatus(404);
    }

    #[Test]
    public function readiness_reports_dependencies_without_internal_details(): void
    {
        $this->getJson('/api/v1/health/ready')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['status' => 'ok', 'checks' => ['database' => 'up', 'cache' => 'up']]]);
    }

    #[Test]
    public function server_errors_hide_internals_when_debug_is_off(): void
    {
        config(['app.debug' => false]);
        $this->app['router']->middleware('api')->get('/api/v1/_test/boom', fn () => throw new \RuntimeException('SQLSTATE secret detail'));

        $response = $this->getJson('/api/v1/_test/boom')->assertStatus(500)->assertJsonPath('code', 'SERVER_ERROR');

        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $response->assertJsonMissingPath('debug');
    }

    #[Test]
    public function the_dashboard_only_shows_figures_the_user_may_see(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Cashier))
            ->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.cards', [])
            ->assertJsonPath('data.recent_activity', null);

        $this->actingAs($this->userWithRole(SystemRole::Admin))
            ->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonStructure(['data' => ['cards' => ['active_users', 'active_branches', 'roles'], 'recent_activity']]);
    }
}
