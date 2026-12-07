<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AppUpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpdateChangelogTest extends TestCase
{
    use RefreshDatabase;

    public function test_updates_page_renders_with_parsed_changelog(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $service = app(AppUpdateService::class);
        $changelog = $service->parseChangelog();

        $this->assertNotEmpty($changelog);
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $changelog[0]['version']);
        $this->assertNotEmpty($changelog[0]['sections']);

        $response = $this->actingAs($admin)->get('/radius/updates');
        $response->assertOk();
    }

    public function test_updates_status_endpoint_returns_json(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $response = $this->actingAs($admin)->getJson('/radius/updates/status');
        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonStructure([
                'ok',
                'status' => ['status', 'step', 'log'],
            ]);
    }
}
