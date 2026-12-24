<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cors_preflight_allows_the_react_dev_server(): void
    {
        $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:5173',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,authorization',
        ])
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');
    }

    public function test_cors_does_not_allow_unknown_origins(): void
    {
        $response = $this->withHeader('Origin', 'https://evil.example')->getJson('/api/v1/health');

        $response->assertOk();
        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_cors_headers_are_sent_on_real_requests(): void
    {
        $this->withHeader('Origin', 'http://127.0.0.1:5173')->getJson('/api/v1/health')
            ->assertHeader('Access-Control-Allow-Origin', 'http://127.0.0.1:5173');
    }

    public function test_unknown_api_routes_return_a_json_404(): void
    {
        $this->get('/api/v1/does-not-exist')
            ->assertNotFound()
            ->assertExactJson(['success' => false, 'message' => 'The requested resource was not found.']);
    }

    public function test_wrong_http_method_returns_a_json_405(): void
    {
        $this->deleteJson('/api/v1/health')
            ->assertStatus(405)
            ->assertJsonPath('success', false);
    }

    public function test_the_dashboard_shows_system_stats_only_to_admins(): void
    {
        $resident = $this->userWithRole(RoleSlug::Resident);
        $admin = $this->userWithRole(RoleSlug::Admin);

        $this->withTokenFor($resident)->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.user.role', 'resident')
            ->assertJsonMissingPath('data.system');

        $this->forgetAuthenticatedUser();
        $this->withTokenFor($admin)->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.system.users.total', 2)
            ->assertJsonPath('data.system.users.by_role.admin', 1)
            ->assertJsonPath('data.system.users.by_role.resident', 1);
    }

    public function test_planned_modules_answer_501_instead_of_fake_data(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin));

        // collection-agents was replaced by /admin/collectors in STEP 11; rewards now returns
        // the user's own points (read-only), see RewardsWasteActivityTest; recycling-centers and
        // recycling-records were built in STEP 17, see RecyclingCenterTest.
        foreach (['pickup-requests', 'feedback'] as $module) {
            $this->getJson("/api/v1/{$module}")
                ->assertStatus(501)
                ->assertJsonPath('success', false);
        }
    }

    public function test_planned_modules_still_require_authentication(): void
    {
        $this->getJson('/api/v1/pickup-requests')->assertUnauthorized();
    }
}
