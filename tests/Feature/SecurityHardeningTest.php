<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Voucher;
use App\Services\TemplateSanitizer;
use App\Services\VoucherRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_locks_out_after_five_failed_attempts_per_account(): void
    {
        RateLimiter::clear('login:acct:admin|127.0.0.1');
        RateLimiter::clear('login:ip:127.0.0.1');

        User::factory()->create([
            'username' => 'admin',
            'email' => 'admin@example.com',
            'password' => Hash::make('correct-pass'),
            'is_active' => true,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $res = $this->post('/login', [
                'login' => 'admin',
                'password' => 'wrong-pass',
            ]);
            $res->assertSessionHasErrors('login');
        }

        // 6th attempt should be locked out even with correct password
        $locked = $this->post('/login', [
            'login' => 'admin',
            'password' => 'correct-pass',
        ]);
        $locked->assertSessionHasErrors('login');
        $this->assertStringContainsString(
            'Terlalu banyak percobaan login',
            (string) session('errors')->first('login')
        );
    }

    public function test_login_blocks_password_spraying_across_different_usernames_from_same_ip(): void
    {
        RateLimiter::clear('login:ip:127.0.0.1');

        for ($i = 0; $i < 20; $i++) {
            $res = $this->post('/login', [
                'login' => "spray_user_{$i}",
                'password' => 'guess123',
            ]);
            $res->assertSessionHasErrors('login');
        }

        // 21st attempt with a brand new username from same IP must be blocked by per-IP limiter
        $blocked = $this->post('/login', [
            'login' => 'brand_new_target',
            'password' => 'guess123',
        ]);
        $blocked->assertSessionHasErrors('login');
        $this->assertStringContainsString(
            'Terlalu banyak percobaan login dari IP ini',
            (string) session('errors')->first('login')
        );
    }

    public function test_template_sanitizer_strips_xss_while_preserving_valid_voucher_markup(): void
    {
        $dirtyHtml = '<table style="width:190px;"><tr><td onclick="x()">{{username}}<script>window.x=1</script><img src="logo.png" onerror="x()"><a href="javascript:void(0)">link</a></td></tr></table>';
        $cleanHtml = TemplateSanitizer::sanitizeHtml($dirtyHtml);

        $this->assertStringContainsString('<table style="width:190px;">', $cleanHtml);
        $this->assertStringContainsString('{{username}}', $cleanHtml);
        $this->assertStringNotContainsString('<script', strtolower($cleanHtml));
        $this->assertStringNotContainsString('onclick=', strtolower($cleanHtml));
        $this->assertStringNotContainsString('onerror=', strtolower($cleanHtml));
        $this->assertStringNotContainsString('javascript:', strtolower($cleanHtml));

        $dirtyCss = '.box { color: red; } </style><script>x()</script> @import url("http://evil");';
        $cleanCss = TemplateSanitizer::sanitizeCss($dirtyCss);

        $this->assertStringContainsString('.box { color: red; }', $cleanCss);
        $this->assertStringNotContainsString('</style>', strtolower($cleanCss));
        $this->assertStringNotContainsString('<script', strtolower($cleanCss));
        $this->assertStringNotContainsString('@import', strtolower($cleanCss));
    }

    public function test_voucher_renderer_renders_qr_without_inline_script_tag(): void
    {
        $voucher = new Voucher([
            'username' => 'TEST123',
            'password' => 'TEST123',
            'user_mode' => 'vc',
            'price' => 5000,
            'validity' => '1d',
        ]);

        $rendered = VoucherRenderer::render(
            templateHtml: '<div>{{qrcode}}</div>',
            voucher: $voucher,
            branding: ['dns_name' => 'hotspot.local</script><svg onload=x>'],
            logoUrl: null,
            showQr: true,
            num: 1,
        );

        $this->assertStringContainsString('data-qr-url=', $rendered);
        $this->assertStringNotContainsString('<script', strtolower($rendered));
        $this->assertStringNotContainsString('</script>', strtolower($rendered));
    }

    public function test_svg_logo_upload_is_rejected(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $svgFile = UploadedFile::fake()->createWithContent(
            'evil.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>x()</script></svg>'
        );

        $response = $this->actingAs($admin)->post('/radius/logos', [
            'logo' => $svgFile,
            'name' => 'SVG Test',
        ]);

        $response->assertSessionHasErrors('logo');
    }

    public function test_security_headers_are_present_and_status_iframe_is_allowed(): void
    {
        $loginRes = $this->get('/login');
        $loginRes->assertHeader('X-Content-Type-Options', 'nosniff');
        $loginRes->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $loginRes->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

        $statusRes = $this->get('/status?name=demo');
        $statusRes->assertHeader('X-Content-Type-Options', 'nosniff');
        $statusRes->assertHeaderMissing('X-Frame-Options');
    }

    public function test_vpn_hub_rejects_injected_public_host_and_invalid_subnet(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $res = $this->actingAs($admin)->post('/radius/vpn/hub', [
            'name' => 'CHR-Inject',
            'public_host' => "vpn.test.id\nPostUp=/bin/sh",
            'api_port' => 8728,
            'api_username' => 'admin',
            'api_password' => 'secret',
            'vm_protocol' => 'wireguard',
            'subnet' => '10.99.0.0/99',
            'hub_vpn_ip' => '10.99.0.1',
            'server_vpn_ip' => '10.99.0.2',
            'wg_interface' => 'wg-radiusops',
            'wg_port' => 51820,
            'ppp_profile' => 'vpn-radiusops',
            'server_ppp_username' => 'radiusops-server',
            'sync_chr' => false,
        ]);

        $res->assertSessionHasErrors(['public_host', 'subnet']);
    }

    public function test_csv_exports_neutralize_spreadsheet_formula_injection(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        Voucher::create([
            'batch_code' => 'BATCH-SEC',
            'username' => 'USR01',
            'password' => 'USR01',
            'user_mode' => 'vc',
            'profile' => '5M',
            'validity' => '1d',
            'price' => 5000,
            'comment' => '=cmd|"/C calc"!A0',
            'synced_to_radius' => false,
        ]);

        $res = $this->actingAs($admin)->get('/radius/users/export-csv');
        $res->assertOk();
        $csv = $res->streamedContent();

        $this->assertStringContainsString("'=cmd|", $csv);
        $this->assertStringNotContainsString(',"=cmd|', $csv);
    }
}
