<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\HotspotLogo;
use App\Models\PppoeUser;
use App\Models\Router;
use App\Models\ServicePackage;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BackupRestoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_portable_backup_and_restore_across_vm_migration(): void
    {
        Storage::fake('public');

        $admin = User::factory()->create([
            'username' => 'admin_vm',
            'email' => 'admin_vm@example.com',
            'is_active' => true,
        ]);

        // Seed realistic VM Lama state (router with encrypted password, profile, voucher, pppoe, template, logo, setting)
        $router = Router::create([
            'name' => 'BNG-01',
            'host' => '10.25.25.2',
            'port' => 8728,
            'username' => 'apiuser',
            'password' => 'SuperSecretMikrotikPass!',
            'timeout' => 5,
            'use_ssl' => false,
            'radius_secret' => 'BNG01',
            'coa_port' => 3799,
            'service_type' => 'both',
            'is_active' => true,
            'configure_mikrotik_radius' => true,
            'radius_server_ip' => '192.168.201.28',
        ]);

        $profile = ServicePackage::create([
            'name' => 'Hotspot-1Hari',
            'code' => 'HS-1D',
            'service_type' => 'hotspot',
            'rate_limit' => '10M/10M',
            'validity' => '1d',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'price' => 3000,
            'selling_price' => 5000,
            'is_active' => true,
        ]);

        Voucher::create([
            'router_id' => $router->id,
            'service_package_id' => $profile->id,
            'batch_code' => 'BATCH-01',
            'username' => 'vc9999',
            'password' => 'vc9999',
            'user_mode' => 'vc',
            'profile' => $profile->name,
            'price' => 5000,
            'validity' => '1d',
        ]);

        PppoeUser::create([
            'service_package_id' => $profile->id,
            'username' => 'ppp001',
            'password' => 'pppsecret',
            'profile' => $profile->name,
            'customer_name' => 'Andi',
            'is_active' => true,
        ]);

        VoucherTemplate::create([
            'name' => 'Custom Card',
            'slug' => 'custom-card',
            'type' => 'custom',
            'html_content' => '<div class="card">{{username}}</div>',
            'css_content' => '.card { color: #111; }',
            'is_default' => true,
            'is_system' => false,
        ]);

        // Valid 1x1 PNG binary
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );
        Storage::disk('public')->put('logos/brand.png', $pngBytes);

        HotspotLogo::create([
            'name' => 'Brand Logo',
            'filename' => 'brand.png',
            'path' => 'logos/brand.png',
            'mime_type' => 'image/png',
            'size_bytes' => strlen($pngBytes),
            'is_default' => true,
        ]);

        AppSetting::setValue('hotspot_name', 'NET LAMA');
        AppSetting::setValue('radius_server_ip', '192.168.201.28');

        // 1. Download backup from VM Lama
        $downloadRes = $this->actingAs($admin)->post('/radius/backup/download', [
            'include_radacct' => true,
            'include_users' => false,
        ]);
        $downloadRes->assertOk();
        $backupBinary = $downloadRes->getContent();
        $this->assertNotEmpty($backupBinary);
        $this->assertTrue(str_starts_with($backupBinary, "\x1f\x8b"));

        // 2. Inspect backup file via endpoint
        $uploadForInspect = UploadedFile::fake()->createWithContent('backup.json.gz', $backupBinary);
        $inspectRes = $this->actingAs($admin)->post('/radius/backup/inspect', [
            'backup_file' => $uploadForInspect,
        ]);
        $inspectRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('manifest.app', 'RadiusOps')
            ->assertJsonPath('manifest.counts.routers', 1)
            ->assertJsonPath('manifest.counts.vouchers', 1)
            ->assertJsonPath('manifest.counts.logo_files', 1);

        // 3. Simulate fresh VM Baru: wipe all data & logo file
        Voucher::query()->delete();
        PppoeUser::query()->delete();
        ServicePackage::query()->delete();
        Router::query()->delete();
        VoucherTemplate::query()->delete();
        HotspotLogo::query()->delete();
        AppSetting::query()->delete();
        Storage::disk('public')->delete('logos/brand.png');

        $this->assertDatabaseCount('routers', 0);
        $this->assertFalse(Storage::disk('public')->exists('logos/brand.png'));

        // 4. Restore backup onto VM Baru with a NEW RADIUS Server IP
        $uploadForRestore = UploadedFile::fake()->createWithContent('backup.json.gz', $backupBinary);
        $restoreRes = $this->actingAs($admin)->post('/radius/backup/restore', [
            'backup_file' => $uploadForRestore,
            'restore_radius' => false,
            'restore_radacct' => false,
            'restore_users' => false,
            'new_radius_server_ip' => '192.168.201.99',
            'push_mikrotik' => false,
        ]);
        $restoreRes->assertRedirect('/radius/backup')
            ->assertSessionHas('success')
            ->assertSessionMissing('error');

        // 5. Verify all data, decrypted router password, new VM IP, and logo PNG restored intact
        AppSetting::forgetCache();
        $restoredRouter = Router::query()->firstOrFail();
        $this->assertSame('BNG-01', $restoredRouter->name);
        $this->assertSame('SuperSecretMikrotikPass!', $restoredRouter->password);
        $this->assertSame('192.168.201.99', $restoredRouter->radius_server_ip);

        $this->assertDatabaseHas('service_packages', ['name' => 'Hotspot-1Hari']);
        $this->assertDatabaseHas('vouchers', ['username' => 'vc9999']);
        $this->assertDatabaseHas('pppoe_users', ['username' => 'ppp001']);
        $this->assertDatabaseHas('voucher_templates', ['slug' => 'custom-card']);
        $this->assertSame('NET LAMA', AppSetting::getValue('hotspot_name'));
        $this->assertSame('192.168.201.99', AppSetting::getValue('radius_server_ip'));
        $this->assertTrue(Storage::disk('public')->exists('logos/brand.png'));
        $this->assertDatabaseHas('users', ['username' => 'admin_vm']);
    }

    public function test_inspect_rejects_invalid_backup_file(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $badFile = UploadedFile::fake()->createWithContent('not-backup.json', '{"hello":"world"}');

        $res = $this->actingAs($admin)->post('/radius/backup/inspect', [
            'backup_file' => $badFile,
        ]);

        $res->assertStatus(422)->assertJsonPath('ok', false);
    }

    public function test_restore_sanitizes_tampered_templates_and_blocks_non_image_logo_files(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['is_active' => true]);

        $tampered = [
            'manifest' => ['app' => 'RadiusOps', 'format_version' => 1],
            'panel' => [
                'app_settings' => [],
                'routers' => [],
                'service_packages' => [],
                'vouchers' => [],
                'pppoe_users' => [],
                'voucher_templates' => [
                    [
                        'name' => 'Evil',
                        'slug' => 'evil-tpl',
                        'type' => 'custom',
                        'html_content' => '<div onclick="x()">Hi<script>alert(1)</script></div>',
                        'css_content' => '.a{color:red}</style><script>x()</script>',
                        'is_default' => false,
                        'is_system' => false,
                    ],
                ],
                'hotspot_logos' => [],
            ],
            'radius' => [],
            'files' => [
                'logos' => [
                    [
                        'filename' => '../../shell.php',
                        'content_base64' => base64_encode('<?php system($_GET["c"]); ?>'),
                    ],
                    [
                        'filename' => 'xss.svg',
                        'content_base64' => base64_encode('<svg><script>alert(1)</script></svg>'),
                    ],
                ],
            ],
        ];

        $file = UploadedFile::fake()->createWithContent('tampered.json.gz', gzencode(json_encode($tampered)));
        $res = $this->actingAs($admin)->post('/radius/backup/restore', [
            'backup_file' => $file,
            'restore_radius' => false,
        ]);
        $res->assertRedirect('/radius/backup')
            ->assertSessionHas('success')
            ->assertSessionMissing('error');

        $tpl = VoucherTemplate::where('slug', 'evil-tpl')->firstOrFail();
        $this->assertStringNotContainsString('<script', strtolower($tpl->html_content));
        $this->assertStringNotContainsString('onclick=', strtolower($tpl->html_content));
        $this->assertStringNotContainsString('</style>', strtolower($tpl->css_content));

        $this->assertFalse(Storage::disk('public')->exists('logos/shell.php'));
        $this->assertFalse(Storage::disk('public')->exists('logos/xss.svg'));
    }
}
