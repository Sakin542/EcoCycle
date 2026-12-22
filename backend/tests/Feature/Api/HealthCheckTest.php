<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_reports_a_connected_database(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'EcoCycle API is running',
                'database' => 'connected',
                'version' => 'v1',
            ]);
    }

    public function test_the_app_really_talks_to_mysql(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('ecocycle_testing', DB::connection()->getDatabaseName());
        $this->assertSame(5, DB::table('roles')->count());
    }

    public function test_health_endpoint_returns_503_without_leaking_details_when_database_is_down(): void
    {
        // Point the default connection at a database that cannot be opened (fails instantly),
        // then restore it so RefreshDatabase can roll back its transaction on `mysql`.
        $missing = storage_path('framework/testing/missing-dir/nope.sqlite');
        config([
            'database.connections.broken' => ['driver' => 'sqlite', 'database' => $missing, 'prefix' => ''],
            'database.default' => 'broken',
        ]);

        try {
            $response = $this->getJson('/api/v1/health')
                ->assertStatus(503)
                ->assertJson(['success' => false, 'database' => 'disconnected']);
        } finally {
            config(['database.default' => 'mysql']);
        }

        $body = $response->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('nope.sqlite', $body);
        $this->assertStringNotContainsString('missing-dir', $body);
    }

    public function test_api_responses_carry_security_headers(): void
    {
        $this->getJson('/api/v1/health')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
    }
}
