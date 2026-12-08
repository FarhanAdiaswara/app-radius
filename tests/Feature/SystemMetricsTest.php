<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SystemMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_system_metrics_endpoint(): void
    {
        $this->getJson('/dashboard/system-metrics')->assertStatus(401);
    }

    public function test_authenticated_admin_receives_vm_cpu_ram_disk_and_swap_metrics(): void
    {
        config()->set('database.connections.radius', ['driver' => 'sqlite', 'database' => ':memory:']);
        DB::purge('radius');

        $admin = User::factory()->create(['is_active' => true]);

        // 1. Live JSON endpoint returns structured CPU, RAM, Disk, Swap metrics
        $res = $this->actingAs($admin)->getJson('/dashboard/system-metrics');
        $res->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonStructure([
                'ok',
                'metrics' => [
                    'platform',
                    'hostname',
                    'os',
                    'kernel',
                    'php_version',
                    'uptime_seconds',
                    'cpu' => ['percent', 'cores', 'load_1m', 'load_5m', 'load_15m'],
                    'ram' => ['total_bytes', 'used_bytes', 'free_bytes', 'percent'],
                    'disk' => ['mount', 'total_bytes', 'used_bytes', 'free_bytes', 'percent'],
                    'swap' => ['enabled', 'total_bytes', 'used_bytes', 'free_bytes', 'percent'],
                    'collected_at',
                ],
            ]);

        $this->assertGreaterThan(0, (int) $res->json('metrics.disk.total_bytes'));
        $this->assertGreaterThanOrEqual(1, (int) $res->json('metrics.cpu.cores'));

        // 2. Dashboard Inertia page includes initial systemMetrics prop
        $pageRes = $this->actingAs($admin)->get('/dashboard')->assertOk();
        $pageProps = $pageRes->viewData('page')['props'] ?? [];
        $this->assertArrayHasKey('systemMetrics', $pageProps);
        $this->assertArrayHasKey('cpu', $pageProps['systemMetrics']);
        $this->assertArrayHasKey('ram', $pageProps['systemMetrics']);
        $this->assertArrayHasKey('disk', $pageProps['systemMetrics']);
        $this->assertArrayHasKey('swap', $pageProps['systemMetrics']);
    }
}
