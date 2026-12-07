<?php

namespace Tests\Feature;

use App\Models\Router;
use App\Models\ServicePackage;
use App\Models\User;
use App\Models\VpnHub;
use App\Models\VpnPeer;
use App\Models\VpnPortForward;
use App\Services\VpnHubService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VpnTunnelTest extends TestCase
{
    use RefreshDatabase;

    public function test_wireguard_keypair_generation_produces_valid_32_byte_base64_keys(): void
    {
        $service = app(VpnHubService::class);
        $kp = $service->generateWireGuardKeypair();

        $this->assertSame(32, strlen(base64_decode($kp['private'], true)));
        $this->assertSame(32, strlen(base64_decode($kp['public'], true)));
        $this->assertNotSame($kp['private'], $kp['public']);
    }

    public function test_can_save_vpn_hub_add_branch_peers_and_generate_scripts_for_wireguard_l2tp_and_sstp(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        // 1. Save CHR Hub (skip live API sync in unit test)
        $res = $this->actingAs($admin)->post('/radius/vpn/hub', [
            'name' => 'CHR-Jakarta-Hub',
            'public_host' => '103.55.10.20',
            'api_port' => 8728,
            'api_username' => 'admin',
            'api_password' => 'chr-secret',
            'api_use_ssl' => false,
            'vm_protocol' => 'wireguard',
            'subnet' => '10.99.0.0/24',
            'hub_vpn_ip' => '10.99.0.1',
            'server_vpn_ip' => '10.99.0.2',
            'wg_interface' => 'wg-radiusops',
            'wg_port' => 51820,
            'ppp_profile' => 'vpn-radiusops',
            'l2tp_ipsec_secret' => 'ipsec-key-123',
            'server_ppp_username' => 'radiusops-server',
            'sync_chr' => false,
        ]);
        $res->assertRedirect('/radius/vpn');

        $hub = VpnHub::query()->firstOrFail();
        $hub->update(['chr_wg_public_key' => base64_encode(random_bytes(32))]);
        $this->assertNotEmpty($hub->server_wg_public_key);
        $this->assertNotEmpty($hub->server_wg_private_key);

        // Pre-seed system-managed Hotspot & PPPoE profiles so branch script includes them automatically
        ServicePackage::create([
            'name' => 'Paket-1Hari',
            'code' => 'PKT-1D',
            'service_type' => 'hotspot',
            'mikrotik_group' => 'rad-hs-1-Paket-1Hari',
            'rate_limit' => '5M/5M',
            'validity' => '1d',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'add_mac_cookie' => true,
            'mac_cookie_timeout' => '3d 00:00:00',
            'price' => 3000,
            'selling_price' => 5000,
            'is_active' => true,
        ]);

        ServicePackage::create([
            'name' => 'Home-20M',
            'code' => 'HOME-20M',
            'service_type' => 'pppoe',
            'mikrotik_group' => 'rad-pppoe-2-Home-20M',
            'local_address' => '10.10.0.1',
            'remote_pool' => 'pool-pppoe',
            'rate_limit' => '20M/20M',
            'expire_mode' => 'unlimited',
            'shared_users' => 1,
            'price' => 150000,
            'selling_price' => 175000,
            'is_active' => true,
        ]);

        // 2. Add WireGuard branch peer (auto-allocates 10.99.0.10 & registers Router)
        $wgRes = $this->actingAs($admin)->post('/radius/vpn/peers', [
            'name' => 'Cabang-WireGuard',
            'protocol' => 'wireguard',
            'service_type' => 'hotspot',
            'coa_port' => 3799,
            'radius_secret' => 'WGSECRET01',
            'sync_chr' => false,
            'register_nas' => true,
        ]);
        $wgRes->assertRedirect('/radius/vpn');

        $wgPeer = VpnPeer::where('name', 'Cabang-WireGuard')->firstOrFail();
        $this->assertSame('10.99.0.10', $wgPeer->vpn_ip);
        $this->assertTrue($wgPeer->nat_api_enabled);
        $this->assertGreaterThanOrEqual(20000, $wgPeer->nat_api_port);
        $this->assertLessThanOrEqual(59999, $wgPeer->nat_api_port);
        $this->assertNotEmpty($wgPeer->wg_public_key);
        $this->assertNotEmpty($wgPeer->wg_private_key);
        $this->assertDatabaseHas('routers', [
            'host' => '10.99.0.10',
            'radius_secret' => 'WGSECRET01',
            'radius_server_ip' => '10.99.0.2',
        ]);

        // 3. Add L2TP branch peer (system auto-allocates 10.99.0.11 & distinct random CHR port, ignoring manual overrides)
        $this->actingAs($admin)->post('/radius/vpn/peers', [
            'name' => 'Cabang-L2TP',
            'protocol' => 'l2tp',
            'vpn_ip' => '10.99.0.10',
            'nat_api_port' => $wgPeer->nat_api_port,
            'service_type' => 'pppoe',
            'coa_port' => 3799,
            'radius_secret' => 'L2TPSECRET02',
            'sync_chr' => false,
            'register_nas' => false,
        ])->assertRedirect('/radius/vpn');

        $l2tpPeer = VpnPeer::where('name', 'Cabang-L2TP')->firstOrFail();
        $this->assertSame('10.99.0.11', $l2tpPeer->vpn_ip);
        $this->assertGreaterThanOrEqual(20000, $l2tpPeer->nat_api_port);
        $this->assertLessThanOrEqual(59999, $l2tpPeer->nat_api_port);
        $this->assertNotSame($wgPeer->nat_api_port, $l2tpPeer->nat_api_port);
        $this->assertNotEmpty($l2tpPeer->ppp_username);
        $this->assertNotEmpty($l2tpPeer->ppp_password);

        // 4. Verify WireGuard script endpoint (VPN + RADIUS only — profiles are auto-pushed by system, NOT in script)
        $wgScript = $this->actingAs($admin)->getJson("/radius/vpn/peers/{$wgPeer->id}/script");
        $wgScript->assertOk()->assertJsonPath('ok', true);
        $wgText = (string) $wgScript->json('script');
        $this->assertStringContainsString('/interface wireguard add', $wgText);
        $this->assertStringContainsString('address=10.99.0.2 src-address=10.99.0.10 secret="WGSECRET01"', $wgText);
        $this->assertStringContainsString(':if ([:len [/radius find]] > 0) do={', $wgText);
        $this->assertStringContainsString('place-before=([/radius find]->0)', $wgText);
        $this->assertStringNotContainsString('place-before=0', $wgText);
        $this->assertStringContainsString('/ip hotspot profile set [find name!="default"] use-radius=yes', $wgText);
        $this->assertStringContainsString('/ppp aaa set use-radius=no', $wgText);
        $this->assertStringNotContainsString('rad-hs-1-Paket-1Hari', $wgText);
        $this->assertStringNotContainsString('rad-pppoe-2-Home-20M', $wgText);
        $this->assertStringNotContainsString('# 4. Otomatis buat Profile', $wgText);

        // 4b. Verify auto-sync-profiles endpoint marks profiles_synced_at
        $this->assertNull($wgPeer->fresh()->profiles_synced_at);
        $autoSyncRes = $this->actingAs($admin)->postJson("/radius/vpn/peers/{$wgPeer->id}/auto-sync-profiles");
        $autoSyncRes->assertOk()->assertJsonPath('synced', true);
        $this->assertNotNull($wgPeer->fresh()->profiles_synced_at);

        // 5. Verify L2TP script endpoint (VPN + RADIUS only)
        $l2tpScript = $this->actingAs($admin)->getJson("/radius/vpn/peers/{$l2tpPeer->id}/script");
        $l2tpScript->assertOk()->assertJsonPath('ok', true);
        $l2tpText = (string) $l2tpScript->json('script');
        $this->assertStringContainsString('/interface l2tp-client add', $l2tpText);
        $this->assertStringContainsString('use-ipsec=yes ipsec-secret="ipsec-key-123"', $l2tpText);
        $this->assertStringContainsString('address=10.99.0.2 src-address=10.99.0.11 secret="L2TPSECRET02"', $l2tpText);
        $this->assertStringContainsString('/ppp aaa set use-radius=yes accounting=yes', $l2tpText);
        $this->assertStringContainsString('/ip hotspot profile set [find name!="default"] use-radius=no', $l2tpText);
        $this->assertStringNotContainsString('rad-pppoe-2-Home-20M', $l2tpText);
        $this->assertStringNotContainsString('rad-hs-1-Paket-1Hari', $l2tpText);

        // 5. Edit RADIUS branch peer (updates name, service_type, secret, syncs Router, preserves locked VPN IP)
        $origWgIp = $wgPeer->vpn_ip;
        $this->actingAs($admin)->put("/radius/vpn/peers/{$wgPeer->id}", [
            'name' => 'Cabang-WireGuard-Edited',
            'service_type' => 'both',
            'coa_port' => 3799,
            'radius_secret' => 'WGSECRET99',
            'api_port' => 8728,
            'api_username' => 'admin',
            'nat_api_enabled' => true,
            'notes' => 'Lokasi baru',
            'sync_chr' => false,
        ])->assertRedirect('/radius/vpn');

        $wgPeer->refresh();
        $this->assertSame('Cabang-WireGuard-Edited', $wgPeer->name);
        $this->assertSame('both', $wgPeer->service_type);
        $this->assertSame('WGSECRET99', $wgPeer->radius_secret);
        $this->assertSame($origWgIp, $wgPeer->vpn_ip);
        $this->assertDatabaseHas('routers', [
            'host' => $origWgIp,
            'name' => 'Cabang-WireGuard-Edited',
            'radius_secret' => 'WGSECRET99',
        ]);

        // 6. Deleting a VPN peer that is STILL registered in Router & NAS must be blocked
        $blockedDelete = $this->actingAs($admin)->delete("/radius/vpn/peers/{$wgPeer->id}");
        $blockedDelete->assertRedirect('/radius/vpn');
        $blockedDelete->assertSessionHas('error');
        $this->assertDatabaseHas('vpn_peers', ['id' => $wgPeer->id]);

        // 7. Once removed from both Router & FreeRADIUS NAS, deleting the VPN peer succeeds
        Router::query()->where('host', '10.99.0.10')->delete();
        try {
            \App\Models\Radius\Nas::query()->where('nasname', '10.99.0.10')->delete();
        } catch (\Throwable) {
        }
        $okDelete = $this->actingAs($admin)->delete("/radius/vpn/peers/{$wgPeer->id}");
        $okDelete->assertRedirect('/radius/vpn');
        $okDelete->assertSessionHas('success');
        $this->assertDatabaseMissing('vpn_peers', ['id' => $wgPeer->id]);
    }

    public function test_can_manage_standalone_remote_vpn_accounts_and_dst_nat_port_forwards(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        // 1. Setup Hub
        $hub = VpnHub::create([
            'name' => 'CHR-Remote-Hub',
            'public_host' => 'vpn.example.id',
            'api_port' => 8728,
            'api_username' => 'admin',
            'api_password' => 'secret',
            'vm_protocol' => 'wireguard',
            'subnet' => '10.99.0.0/24',
            'hub_vpn_ip' => '10.99.0.1',
            'server_vpn_ip' => '10.99.0.2',
            'wg_interface' => 'wg-radiusops',
            'wg_port' => 51820,
            'ppp_profile' => 'vpn-radiusops',
            'chr_wg_public_key' => base64_encode(random_bytes(32)),
        ]);

        // 2. Create standalone Remote VPN account with Winbox + WebFig + Custom OLT port
        $res = $this->actingAs($admin)->post('/radius/vpn/remote-peers', [
            'name' => 'MikroTik-Gudang',
            'protocol' => 'l2tp',
            'ppp_username' => 'rem-gudang',
            'ppp_password' => 'PassGudang123',
            'sync_chr' => false,
            'preset_winbox' => true,
            'preset_webfig' => true,
            'preset_api' => false,
            'preset_ssh' => false,
            'custom_label' => 'OLT-Web',
            'custom_target_port' => 8080,
        ]);
        $res->assertRedirect('/radius/vpn');

        $remotePeer = VpnPeer::where('name', 'MikroTik-Gudang')->firstOrFail();
        $this->assertSame('remote', $remotePeer->purpose);
        $this->assertSame('10.99.0.10', $remotePeer->vpn_ip);
        $this->assertSame('rem-gudang', $remotePeer->ppp_username);
        $this->assertDatabaseMissing('routers', ['host' => '10.99.0.10']);

        $winboxPf = VpnPortForward::where('vpn_peer_id', $remotePeer->id)->where('service_preset', 'winbox')->firstOrFail();
        $webfigPf = VpnPortForward::where('vpn_peer_id', $remotePeer->id)->where('service_preset', 'webfig')->firstOrFail();
        $customPf = VpnPortForward::where('vpn_peer_id', $remotePeer->id)->where('service_preset', 'custom')->firstOrFail();

        $this->assertSame(8291, $winboxPf->target_port);
        $this->assertSame(80, $webfigPf->target_port);
        $this->assertSame('OLT-Web', $customPf->label);
        $this->assertSame(8080, $customPf->target_port);

        // All public CHR ports must be unique system-assigned random ports in [20000, 59999]
        $ports = [$winboxPf->public_port, $webfigPf->public_port, $customPf->public_port];
        $this->assertCount(3, array_unique($ports));
        foreach ($ports as $port) {
            $this->assertGreaterThanOrEqual(20000, $port);
            $this->assertLessThanOrEqual(59999, $port);
        }

        // 3. Script for standalone remote VPN must NOT contain /radius add, and must list Remote Access Endpoints
        $scriptRes = $this->actingAs($admin)->getJson("/radius/vpn/peers/{$remotePeer->id}/script");
        $scriptRes->assertOk()->assertJsonPath('ok', true);
        $script = (string) $scriptRes->json('script');
        $this->assertStringContainsString('/interface l2tp-client add', $script);
        $this->assertStringContainsString('# Remote Access Endpoints (via DST-NAT CHR):', $script);
        $this->assertStringContainsString("vpn.example.id:{$winboxPf->public_port} -> 10.99.0.10:8291", $script);
        $this->assertStringNotContainsString('/radius add', $script);

        // 4. Add SSH DST-NAT rule on the remote peer (system assigns a unique random port even if manual port passed)
        $addPf = $this->actingAs($admin)->post('/radius/vpn/port-forwards', [
            'vpn_peer_id' => $remotePeer->id,
            'service_preset' => 'ssh',
            'label' => 'SSH-Router',
            'protocol' => 'tcp',
            'public_port' => $winboxPf->public_port,
            'target_port' => 22,
            'sync_chr' => false,
        ]);
        $addPf->assertRedirect('/radius/vpn');

        $sshPf = VpnPortForward::where('label', 'SSH-Router')->firstOrFail();
        $this->assertGreaterThanOrEqual(20000, $sshPf->public_port);
        $this->assertLessThanOrEqual(59999, $sshPf->public_port);
        $this->assertNotContains($sshPf->public_port, $ports);
        $this->assertTrue($sshPf->is_active);

        // 5. Edit remote VPN peer & edit DST-NAT port forward (preserves locked VPN IP & public CHR port)
        $origSshPubPort = $sshPf->public_port;
        $this->actingAs($admin)->put("/radius/vpn/peers/{$remotePeer->id}", [
            'name' => 'MikroTik-Gudang-Utara',
            'ppp_username' => 'rem-gudang-utara',
            'notes' => 'Updated note',
            'sync_chr' => false,
        ])->assertRedirect('/radius/vpn');

        $remotePeer->refresh();
        $this->assertSame('MikroTik-Gudang-Utara', $remotePeer->name);
        $this->assertSame('rem-gudang-utara', $remotePeer->ppp_username);
        $this->assertSame('10.99.0.10', $remotePeer->vpn_ip);

        $this->actingAs($admin)->put("/radius/vpn/port-forwards/{$sshPf->id}", [
            'service_preset' => 'custom',
            'label' => 'SSH-Alt',
            'protocol' => 'tcp',
            'target_ip' => '10.99.0.10',
            'target_port' => 2222,
            'notes' => 'Port SSH baru',
            'sync_chr' => false,
        ])->assertRedirect('/radius/vpn');

        $sshPf->refresh();
        $this->assertSame('SSH-Alt', $sshPf->label);
        $this->assertSame(2222, $sshPf->target_port);
        $this->assertSame($origSshPubPort, $sshPf->public_port);

        // 6. Toggle port forward and toggle remote peer
        $this->actingAs($admin)->post("/radius/vpn/port-forwards/{$sshPf->id}/toggle")->assertRedirect('/radius/vpn');
        $this->assertFalse($sshPf->fresh()->is_active);

        $this->actingAs($admin)->post("/radius/vpn/peers/{$remotePeer->id}/toggle")->assertRedirect('/radius/vpn');
        $this->assertFalse($remotePeer->fresh()->is_active);

        // 7. Delete port forward & delete remote peer (cascades remaining port forwards)
        $this->actingAs($admin)->delete("/radius/vpn/port-forwards/{$sshPf->id}")->assertRedirect('/radius/vpn');
        $this->assertDatabaseMissing('vpn_port_forwards', ['id' => $sshPf->id]);

        $this->actingAs($admin)->delete("/radius/vpn/peers/{$remotePeer->id}")->assertRedirect('/radius/vpn');
        $this->assertDatabaseMissing('vpn_peers', ['id' => $remotePeer->id]);
        $this->assertSame(0, VpnPortForward::where('vpn_hub_id', $hub->id)->count());
    }
}
