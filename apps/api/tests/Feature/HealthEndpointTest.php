<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    public function test_health_endpoint_reports_all_core_services_ready(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertOk()
            ->assertJson([
                'status' => 'ok',
                'services' => [
                    'postgres' => true,
                    'postgis' => true,
                    'redis' => true,
                    'meilisearch' => true,
                    'minio' => true,
                ],
            ]);
    }

    public function test_health_endpoint_returns_503_when_a_dependency_is_unavailable(): void
    {
        Http::fake([
            '*' => Http::response(['status' => 'unavailable'], 503),
        ]);

        $response = $this->getJson('/api/v1/health');

        $response->assertStatus(503)
            ->assertJson([
                'status' => 'degraded',
                'services' => [
                    'postgres' => true,
                    'postgis' => true,
                    'redis' => true,
                    'meilisearch' => false,
                    'minio' => true,
                ],
            ]);
    }
}
