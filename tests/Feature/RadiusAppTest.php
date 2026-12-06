<?php

namespace Tests\Feature;

use App\Models\Radius\Radacct;
use App\Models\Radius\Radcheck;
use App\Models\Radius\Radreply;
use App\Models\Router;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RadiusAppTest extends TestCase
{
    use RefreshDatabase;

    public function test_radius_models_use_dedicated_radius_connection_without_timestamps(): void
    {
        $this->assertSame('radius', (new Radcheck())->getConnectionName());
        $this->assertSame('radcheck', (new Radcheck())->getTable());
        $this->assertFalse((new Radcheck())->timestamps);

        $this->assertSame('radius', (new Radreply())->getConnectionName());
        $this->assertSame('radreply', (new Radreply())->getTable());
        $this->assertFalse((new Radreply())->timestamps);

        $this->assertSame('radius', (new Radacct())->getConnectionName());
        $this->assertSame('radacct', (new Radacct())->getTable());
        $this->assertFalse((new Radacct())->timestamps);
    }

    public function test_guest_is_redirected_to_custom_login_page(): void
    {
        $this->get('/radius/sessions')->assertRedirect('/login');
        $this->get('/login')->assertOk();
    }

    public function test_active_user_can_login_with_username_or_email(): void
    {
        $user = User::create([
            'name' => 'Admin Test',
            'username' => 'admin_test',
            'email' => 'admin_test@radius.local',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        // Login with username
        $this->post('/login', [
            'login' => 'admin_test',
            'password' => 'secret123',
        ])->assertRedirect('/radius/sessions');

        $this->assertAuthenticatedAs($user);

        // Logout then login with email
        $this->post('/logout')->assertRedirect('/login');

        $this->post('/login', [
            'login' => 'admin_test@radius.local',
            'password' => 'secret123',
        ])->assertRedirect('/radius/sessions');

        $this->assertAuthenticatedAs($user);
    }

    public function test_inactive_user_cannot_login(): void
    {
        User::create([
            'name' => 'Inactive User',
            'username' => 'blocked_user',
            'email' => 'blocked@radius.local',
            'password' => Hash::make('secret123'),
            'role' => 'operator',
            'is_active' => false,
        ]);

        $this->post('/login', [
            'login' => 'blocked_user',
            'password' => 'secret123',
        ])->assertSessionHasErrors('login');

        $this->assertGuest();
    }

    public function test_sessions_page_and_stream_handle_offline_radius_and_mikrotik_gracefully(): void
    {
        $user = User::create([
            'name' => 'Admin Live',
            'username' => 'admin_live',
            'email' => 'admin_live@radius.local',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        // Point radius connection to an unreachable port so we test clear error reporting
        config()->set('database.connections.radius.host', '127.0.0.1');
        config()->set('database.connections.radius.port', '1');

        $router = Router::create([
            'name' => 'Test Unreachable NAS',
            'host' => '127.0.0.1',
            'port' => 1,
            'username' => 'admin',
            'password' => 'secret',
            'timeout' => 1,
            'use_ssl' => false,
            'service_type' => 'both',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/radius/sessions')
            ->assertOk();

        $this->actingAs($user)
            ->getJson('/radius/sessions/stream?router_id='.$router->id)
            ->assertOk()
            ->assertJsonPath('radiusStatus.connected', false)
            ->assertJsonPath('mikrotikStatus.connected', false)
            ->assertJsonStructure([
                'sessions',
                'summary' => ['total', 'hotspot', 'pppoe'],
                'radiusStatus' => ['connected', 'error'],
                'mikrotikStatus' => ['connected', 'error'],
                'lastSyncedAt',
            ]);
    }
}
