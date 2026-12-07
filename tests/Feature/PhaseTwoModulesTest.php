<?php

namespace Tests\Feature;

use App\Models\HotspotLogo;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherTemplate;
use App\Services\VoucherTemplatePresets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PhaseTwoModulesTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::create([
            'name' => 'Admin Phase 2',
            'username' => 'admin_p2',
            'email' => 'admin_p2@radius.local',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    public function test_public_status_endpoint_returns_embed_html_and_cors_json(): void
    {
        config()->set('database.connections.radius.host', '127.0.0.1');
        config()->set('database.connections.radius.port', '1');

        Voucher::create([
            'batch_code' => 'VC-TEST-01',
            'username' => 'VCTEST99',
            'password' => 'VCTEST99',
            'user_mode' => 'vc',
            'profile' => 'hotspot-5m',
            'validity' => '1d',
            'rate_limit' => '5M/5M',
            'price' => 5000,
            'synced_to_radius' => false,
        ]);

        // Public HTML iframe embed
        $this->get('/status?name=VCTEST99')
            ->assertOk()
            ->assertSee('id="exp"', false)
            ->assertSee('1d');

        // Public JSON API with CORS header
        $this->get('/status?name=VCTEST99&format=json')
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('found', true)
            ->assertJsonPath('username', 'VCTEST99')
            ->assertJsonPath('profile', 'hotspot-5m');
    }

    public function test_logo_upload_branding_and_deletion_work(): void
    {
        Storage::fake('public');
        $admin = $this->createAdmin();

        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );
        $file = UploadedFile::fake()->createWithContent('hans-logo.png', $pngBytes);

        $this->actingAs($admin)
            ->post('/radius/logos', [
                'logo' => $file,
                'name' => 'Logo Utama',
                'is_default' => true,
            ])
            ->assertRedirect('/radius/logos');

        $logo = HotspotLogo::first();
        $this->assertNotNull($logo);
        $this->assertTrue($logo->is_default);
        Storage::disk('public')->assertExists($logo->path);

        // Update branding
        $this->actingAs($admin)
            ->post('/radius/logos/branding', [
                'hotspot_name' => 'HANS NETWORK',
                'dns_name' => 'hansnetwork.net',
                'currency' => 'Rp',
                'wifi_ssid' => 'HANS-WIFI',
            ])
            ->assertRedirect('/radius/logos');

        // Delete logo
        $this->actingAs($admin)
            ->delete("/radius/logos/{$logo->id}")
            ->assertRedirect('/radius/logos');

        $this->assertDatabaseCount('hotspot_logos', 0);
    }

    public function test_template_editor_crud_and_reset_work(): void
    {
        $admin = $this->createAdmin();

        foreach (VoucherTemplatePresets::all() as $preset) {
            VoucherTemplate::create($preset);
        }

        $defaultTpl = VoucherTemplate::where('slug', 'default')->firstOrFail();

        $this->actingAs($admin)
            ->get('/radius/templates')
            ->assertOk();

        // Update built-in template
        $this->actingAs($admin)
            ->put("/radius/templates/{$defaultTpl->id}", [
                'name' => 'Default Edited',
                'html_content' => '<div>{{username}}</div>',
                'css_content' => '.x { color: red; }',
                'is_default' => true,
            ])
            ->assertRedirect();

        $this->assertSame('<div>{{username}}</div>', $defaultTpl->fresh()->html_content);

        // Reset built-in template back to preset
        $this->actingAs($admin)
            ->post("/radius/templates/{$defaultTpl->id}/reset")
            ->assertRedirect();

        $this->assertStringContainsString('voucher-info', $defaultTpl->fresh()->html_content);

        // Create custom template
        $this->actingAs($admin)
            ->post('/radius/templates', [
                'name' => 'Promo Khusus',
                'type' => 'custom',
                'html_content' => '<div>{{username}} - {{price}}</div>',
                'css_content' => '',
                'is_default' => false,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('voucher_templates', ['name' => 'Promo Khusus']);
    }

    public function test_voucher_generation_print_and_qr_pages_work(): void
    {
        config()->set('database.connections.radius.host', '127.0.0.1');
        config()->set('database.connections.radius.port', '1');

        $admin = $this->createAdmin();

        foreach (VoucherTemplatePresets::all() as $preset) {
            VoucherTemplate::create($preset);
        }

        $this->actingAs($admin)
            ->post('/radius/vouchers/generate', [
                'qty' => 5,
                'user_mode' => 'vc',
                'prefix' => 'HN',
                'length' => 6,
                'charset' => 'alnum',
                'profile' => 'hotspot-5m',
                'validity' => '1d',
                'rate_limit' => '5M/5M',
                'price' => 5000,
                'comment' => 'Batch Test',
            ])
            ->assertRedirect();

        $this->assertDatabaseCount('vouchers', 5);

        $batchCode = Voucher::firstOrFail()->batch_code;

        // Printing without batch must be blocked with clear prompt
        $this->actingAs($admin)
            ->get('/radius/vouchers/print')
            ->assertOk()
            ->assertSee('Silakan pilih salah satu Comment / Batch terlebih dahulu sebelum mencetak voucher.')
            ->assertDontSee('onload="window.print()"', false);

        // Printing with batch succeeds for unused vouchers
        $this->actingAs($admin)
            ->get("/radius/vouchers/print?batch={$batchCode}&qr=1")
            ->assertOk()
            ->assertSee('onload="window.print()"', false);

        $this->actingAs($admin)
            ->get('/radius/status')
            ->assertOk();

        $this->actingAs($admin)
            ->get('/radius/qr')
            ->assertOk();
    }

    public function test_radius_profiles_users_csv_nas_and_dashboard_work(): void
    {
        config()->set('database.connections.radius.host', '127.0.0.1');
        config()->set('database.connections.radius.port', '1');

        $admin = $this->createAdmin();

        // Dashboard
        $this->actingAs($admin)
            ->get('/dashboard')
            ->assertOk();

        // NAS Clients page + Unified Router & NAS create/update/delete
        $this->actingAs($admin)
            ->get('/radius/nas')
            ->assertOk();

        $this->actingAs($admin)
            ->post('/radius/nas', [
                'name' => 'MikroTik-Cabang-01',
                'host' => '192.168.99.1',
                'port' => 8728,
                'username' => 'admin',
                'password' => 'secret123',
                'timeout' => 5,
                'use_ssl' => false,
                'radius_secret' => 'mysecret99',
                'coa_port' => 3799,
                'service_type' => 'both',
                'description' => 'Cabang Utama',
                'is_active' => true,
                'configure_mikrotik_radius' => false,
            ])
            ->assertRedirect('/radius/nas');

        $this->assertDatabaseHas('routers', [
            'name' => 'MikroTik-Cabang-01',
            'host' => '192.168.99.1',
            'coa_port' => 3799,
        ]);

        // RADIUS Profiles page + Create Profile
        $this->actingAs($admin)
            ->get('/radius/profiles')
            ->assertOk();

        $this->actingAs($admin)
            ->post('/radius/profiles', [
                'name' => '1 Bulan',
                'mikrotik_group' => 'Radius',
                'rate_limit' => '100M/100M',
                'validity' => '30d',
                'expire_mode' => 'rem',
                'shared_users' => 1,
                'price' => 600000,
                'selling_price' => 600000,
                'description' => 'Paket Bulanan',
            ])
            ->assertRedirect('/radius/profiles?type=hotspot');

        // Profile name space normalized to hyphen ('1-Bulan')
        $this->assertDatabaseHas('service_packages', [
            'name' => '1-Bulan',
            'mikrotik_group' => 'Radius',
            'expire_mode' => 'rem',
        ]);

        // Unlimited Admin Profile with full MikroTik burst/priority rate limit & MAC Cookie
        $this->actingAs($admin)
            ->post('/radius/profiles', [
                'name' => 'Admin VIP',
                'mikrotik_group' => 'Radius',
                'rate_limit' => '500M/500M 0/0 0/0 8/8 8 100M/100M',
                'validity' => '30d', // should be ignored & stored as null because expire_mode=unlimited
                'expire_mode' => 'unlimited',
                'shared_users' => 5,
                'add_mac_cookie' => true,
                'mac_cookie_timeout' => '3d 00:00:00',
                'sync_mikrotik_cookie' => false,
                'price' => 0,
                'selling_price' => 0,
                'description' => 'Akun Admin Tanpa Batas',
            ])
            ->assertRedirect('/radius/profiles?type=hotspot');

        $this->assertDatabaseHas('service_packages', [
            'name' => 'Admin-VIP',
            'rate_limit' => '500M/500M 0/0 0/0 8/8 8 100M/100M',
            'expire_mode' => 'unlimited',
            'validity' => null,
            'add_mac_cookie' => true,
            'mac_cookie_timeout' => '3d 00:00:00',
        ]);

        // RADIUS Users page + Add Single User + CSV export
        $this->actingAs($admin)
            ->post('/radius/users/single', [
                'username' => '5292',
                'password' => '5292',
                'profile' => '1-Bulan',
                'comment' => 'Manual-Test',
            ])
            ->assertRedirect('/radius/users');

        $this->assertDatabaseHas('vouchers', [
            'username' => '5292',
            'profile' => '1-Bulan',
        ]);

        $this->actingAs($admin)
            ->get('/radius/users')
            ->assertOk();

        $this->actingAs($admin)
            ->get('/radius/users/export-csv')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        // PPPoE Profile (no validity, no MAC cookie) & Dedicated PPPoE User CRUD + Isolir toggle
        $this->actingAs($admin)
            ->post('/radius/profiles', [
                'name' => 'PPPoE 20M',
                'service_type' => 'pppoe',
                'mikrotik_group' => 'Radius',
                'local_address' => '100.64.0.1',
                'remote_pool' => 'cgnat',
                'rate_limit' => '20M/20M 0/0 0/0 8/8 8 10M/10M',
                'validity' => '30d', // ignored for PPPoE -> null
                'shared_users' => 1,
                'price' => 150000,
            ])
            ->assertRedirect('/radius/profiles?type=pppoe');

        $this->assertDatabaseHas('service_packages', [
            'name' => 'PPPoE-20M',
            'service_type' => 'pppoe',
            'mikrotik_group' => 'Radius',
            'remote_pool' => 'cgnat',
            'validity' => null,
            'expire_mode' => 'unlimited',
            'add_mac_cookie' => false,
        ]);

        $this->actingAs($admin)
            ->post('/radius/pppoe-users', [
                'customer_name' => 'Budi Santoso',
                'username' => 'budi@pppoe',
                'password' => 'rahasia123',
                'profile' => 'PPPoE-20M',
                'static_ip' => '100.64.1.10',
                'is_active' => true,
            ])
            ->assertRedirect('/radius/pppoe-users');

        $this->assertDatabaseHas('pppoe_users', [
            'customer_name' => 'Budi Santoso',
            'username' => 'budi@pppoe',
            'profile' => 'PPPoE-20M',
            'static_ip' => '100.64.1.10',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get('/radius/pppoe-users')
            ->assertOk();
    }
}
