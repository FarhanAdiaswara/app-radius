<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Models\Radius\Nas;
use App\Models\Router;
use App\Models\VpnHub;
use App\Models\VpnPeer;
use App\Services\VpnHubService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class VpnController extends Controller
{
    public function __construct(
        private readonly VpnHubService $vpnService,
    ) {}

    public function index(): Response
    {
        $hub = VpnHub::query()->with(['peers.router:id,name,host'])->orderBy('id')->first();

        $hubData = null;
        $peersData = [];
        $nextVpnIp = '10.99.0.10';
        $nextNatApiPort = 18701;

        if ($hub) {
            $hubData = [
                'id' => $hub->id,
                'name' => $hub->name,
                'public_host' => $hub->public_host,
                'api_port' => (int) $hub->api_port,
                'api_username' => $hub->api_username,
                'has_api_password' => ! empty($hub->api_password),
                'api_use_ssl' => (bool) $hub->api_use_ssl,
                'vm_protocol' => $hub->vm_protocol,
                'subnet' => $hub->subnet,
                'hub_vpn_ip' => $hub->hub_vpn_ip,
                'server_vpn_ip' => $hub->server_vpn_ip,
                'wg_interface' => $hub->wg_interface,
                'wg_port' => (int) $hub->wg_port,
                'chr_wg_public_key' => $hub->chr_wg_public_key,
                'server_wg_public_key' => $hub->server_wg_public_key,
                'ppp_profile' => $hub->ppp_profile,
                'has_l2tp_ipsec_secret' => ! empty($hub->l2tp_ipsec_secret),
                'server_ppp_username' => $hub->server_ppp_username,
                'is_active' => (bool) $hub->is_active,
                'chr_synced_at' => $hub->chr_synced_at?->toIso8601String(),
                'vm_connected_at' => $hub->vm_connected_at?->toIso8601String(),
                'last_error' => $hub->last_error,
            ];

            $routerHosts = array_flip(Router::query()->pluck('host')->all());
            $nasHosts = [];
            try {
                $nasHosts = array_flip(Nas::query()->pluck('nasname')->all());
            } catch (Throwable) {
                // Non-fatal if RADIUS DB offline
            }

            $peersData = $hub->peers->map(fn (VpnPeer $p): array => [
                'id' => $p->id,
                'name' => $p->name,
                'protocol' => $p->protocol,
                'vpn_ip' => $p->vpn_ip,
                'wg_public_key' => $p->wg_public_key,
                'ppp_username' => $p->ppp_username,
                'radius_secret' => $p->radius_secret,
                'service_type' => $p->service_type,
                'api_port' => (int) $p->api_port,
                'api_username' => $p->api_username,
                'nat_api_enabled' => (bool) $p->nat_api_enabled,
                'nat_api_port' => $p->nat_api_port ? (int) $p->nat_api_port : null,
                'coa_port' => (int) $p->coa_port,
                'synced_to_chr' => (bool) $p->synced_to_chr,
                'is_active' => (bool) $p->is_active,
                'notes' => $p->notes,
                'router_id' => $p->router_id,
                'router_name' => $p->router?->name,
                'in_nas' => $p->router_id !== null
                    || isset($routerHosts[$p->vpn_ip])
                    || isset($nasHosts[$p->vpn_ip]),
            ])->values()->all();

            try {
                $nextVpnIp = $this->vpnService->nextAvailableVpnIp($hub);
            } catch (Throwable) {
                $nextVpnIp = '10.99.0.10';
            }

            try {
                $nextNatApiPort = $this->vpnService->nextAvailableNatApiPort($hub);
            } catch (Throwable) {
                $nextNatApiPort = 18701;
            }
        }

        return Inertia::render('Radius/VpnTunnel', [
            'hub' => $hubData,
            'peers' => $peersData,
            'nextVpnIp' => $nextVpnIp,
            'nextNatApiPort' => $nextNatApiPort,
            'vmStatus' => $this->vpnService->getVmStatus($hub),
            'canManageVmVpn' => $this->vpnService->canManageVmVpn(),
            'isLinux' => PHP_OS_FAMILY === 'Linux',
            'vpnSudoersCommand' => sprintf(
                "echo 'www-data ALL=(root) NOPASSWD: /usr/bin/bash %s *, /bin/bash %s *' | sudo tee /etc/sudoers.d/app-radius-vpn && sudo chmod 440 /etc/sudoers.d/app-radius-vpn",
                base_path('vpn-tunnel.sh'),
                base_path('vpn-tunnel.sh')
            ),
        ]);
    }

    public function saveHub(Request $request): RedirectResponse
    {
        $existing = VpnHub::query()->orderBy('id')->first();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'public_host' => ['required', 'string', 'max:255'],
            'api_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'api_username' => ['required', 'string', 'max:120'],
            'api_password' => [$existing ? 'nullable' : 'required', 'string', 'max:255'],
            'api_use_ssl' => ['boolean'],
            'vm_protocol' => ['required', 'in:wireguard,sstp,l2tp'],
            'subnet' => ['required', 'string', 'regex:/^\d{1,3}(\.\d{1,3}){3}\/\d{1,2}$/'],
            'hub_vpn_ip' => ['required', 'ip'],
            'server_vpn_ip' => ['required', 'ip', 'different:hub_vpn_ip'],
            'wg_interface' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'wg_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'ppp_profile' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            'l2tp_ipsec_secret' => ['nullable', 'string', 'max:120'],
            'server_ppp_username' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9._-]+$/'],
            'sync_chr' => ['boolean'],
        ]);

        $data = [
            'name' => trim($validated['name']),
            'public_host' => trim($validated['public_host']),
            'api_port' => (int) $validated['api_port'],
            'api_username' => trim($validated['api_username']),
            'api_use_ssl' => (bool) ($validated['api_use_ssl'] ?? ((int) $validated['api_port'] === 8729)),
            'vm_protocol' => $validated['vm_protocol'],
            'subnet' => trim($validated['subnet']),
            'hub_vpn_ip' => trim($validated['hub_vpn_ip']),
            'server_vpn_ip' => trim($validated['server_vpn_ip']),
            'wg_interface' => trim($validated['wg_interface']),
            'wg_port' => (int) $validated['wg_port'],
            'ppp_profile' => trim($validated['ppp_profile']),
            'server_ppp_username' => trim($validated['server_ppp_username']),
            'is_active' => true,
        ];

        if (! empty($validated['api_password'])) {
            $data['api_password'] = $validated['api_password'];
        }

        if (array_key_exists('l2tp_ipsec_secret', $validated) && trim((string) $validated['l2tp_ipsec_secret']) !== '') {
            $data['l2tp_ipsec_secret'] = trim((string) $validated['l2tp_ipsec_secret']);
        }

        if ($existing) {
            if (empty($existing->server_wg_private_key) || empty($existing->server_wg_public_key)) {
                $kp = $this->vpnService->generateWireGuardKeypair();
                $data['server_wg_private_key'] = $kp['private'];
                $data['server_wg_public_key'] = $kp['public'];
            }
            if (empty($existing->server_ppp_password)) {
                $data['server_ppp_password'] = Str::random(20);
            }
            $existing->update($data);
            $hub = $existing->fresh();
        } else {
            $kp = $this->vpnService->generateWireGuardKeypair();
            $data['server_wg_private_key'] = $kp['private'];
            $data['server_wg_public_key'] = $kp['public'];
            $data['server_ppp_password'] = Str::random(20);
            $hub = VpnHub::create($data);
        }

        if ((bool) ($validated['sync_chr'] ?? true)) {
            try {
                $res = $this->vpnService->setupChrHub($hub);
                if (! empty($res['warnings'])) {
                    return redirect()
                        ->route('radius.vpn')
                        ->with('warning', 'Konfigurasi VPN Hub disimpan & disinkronkan ke CHR: '.implode('; ', $res['notes']).'. Catatan: '.implode('; ', $res['warnings']));
                }

                return redirect()
                    ->route('radius.vpn')
                    ->with('success', 'VPN Hub CHR berhasil disimpan & dikonfigurasi: '.implode(' + ', $res['notes']).'.');
            } catch (Throwable $e) {
                $hub->update(['last_error' => $e->getMessage()]);

                return redirect()
                    ->route('radius.vpn')
                    ->with('warning', 'Konfigurasi VPN Hub disimpan, namun gagal koneksi API ke CHR: '.$e->getMessage());
            }
        }

        return redirect()
            ->route('radius.vpn')
            ->with('success', 'Konfigurasi VPN Hub CHR berhasil disimpan.');
    }

    public function syncHub(): RedirectResponse
    {
        $hub = VpnHub::query()->orderBy('id')->first();
        if (! $hub) {
            return redirect()->route('radius.vpn')->with('error', 'Konfigurasi VPN Hub CHR belum disimpan.');
        }

        try {
            $res = $this->vpnService->setupChrHub($hub);
            if (! empty($res['warnings'])) {
                return redirect()
                    ->route('radius.vpn')
                    ->with('warning', 'Sync CHR selesai dengan catatan: '.implode('; ', $res['warnings']));
            }

            return redirect()
                ->route('radius.vpn')
                ->with('success', 'Sinkronisasi ke MikroTik CHR berhasil: '.implode(' + ', $res['notes']).'.');
        } catch (Throwable $e) {
            $hub->update(['last_error' => $e->getMessage()]);

            return redirect()
                ->route('radius.vpn')
                ->with('error', 'Gagal sync ke MikroTik CHR: '.$e->getMessage());
        }
    }

    public function connectVm(): JsonResponse
    {
        $hub = VpnHub::query()->orderBy('id')->first();
        if (! $hub) {
            return response()->json(['ok' => false, 'message' => 'Simpan konfigurasi VPN Hub CHR terlebih dahulu.'], 422);
        }

        $res = $this->vpnService->connectVmToHub($hub);

        return response()->json($res, ! empty($res['ok']) ? 200 : 422);
    }

    public function disconnectVm(): JsonResponse
    {
        $hub = VpnHub::query()->orderBy('id')->first();
        $res = $this->vpnService->disconnectVm($hub);

        return response()->json($res, ! empty($res['ok']) ? 200 : 422);
    }

    public function vmStatus(): JsonResponse
    {
        $hub = VpnHub::query()->orderBy('id')->first();

        return response()->json([
            'ok' => true,
            'status' => $this->vpnService->getVmStatus($hub),
        ]);
    }

    public function storePeer(Request $request): RedirectResponse
    {
        $hub = VpnHub::query()->orderBy('id')->first();
        if (! $hub) {
            return redirect()
                ->route('radius.vpn')
                ->with('error', 'Simpan & sync konfigurasi VPN Hub CHR terlebih dahulu sebelum menambah router cabang.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'protocol' => ['required', 'in:wireguard,l2tp,sstp'],
            'vpn_ip' => ['nullable', 'ip'],
            'radius_secret' => ['nullable', 'string', 'max:60'],
            'service_type' => ['required', 'in:hotspot,pppoe,both'],
            'coa_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'api_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'api_username' => ['nullable', 'string', 'max:120'],
            'api_password' => ['nullable', 'string', 'max:255'],
            'nat_api_enabled' => ['boolean'],
            'nat_api_port' => ['nullable', 'integer', 'min:1024', 'max:65535'],
            'notes' => ['nullable', 'string', 'max:500'],
            'sync_chr' => ['boolean'],
            'register_nas' => ['boolean'],
        ]);

        $vpnIp = trim((string) ($validated['vpn_ip'] ?? '')) ?: $this->vpnService->nextAvailableVpnIp($hub);

        if ($vpnIp === $hub->hub_vpn_ip || $vpnIp === $hub->server_vpn_ip) {
            return redirect()->back()->withErrors(['vpn_ip' => 'IP VPN tidak boleh sama dengan IP Hub CHR atau IP Server RADIUS.']);
        }

        if ($hub->peers()->where('vpn_ip', $vpnIp)->exists()) {
            return redirect()->back()->withErrors(['vpn_ip' => "IP VPN {$vpnIp} sudah digunakan router cabang lain."]);
        }

        $natApiEnabled = (bool) ($validated['nat_api_enabled'] ?? true);
        $natApiPort = null;
        if ($natApiEnabled) {
            $natApiPort = ! empty($validated['nat_api_port'])
                ? (int) $validated['nat_api_port']
                : $this->vpnService->nextAvailableNatApiPort($hub);

            if ($hub->peers()->where('nat_api_port', $natApiPort)->exists()) {
                return redirect()->back()->withErrors(['nat_api_port' => "Port DST-NAT {$natApiPort} sudah digunakan router cabang lain."]);
            }
        }

        $protocol = $validated['protocol'];
        $peerData = [
            'vpn_hub_id' => $hub->id,
            'name' => trim($validated['name']),
            'protocol' => $protocol,
            'vpn_ip' => $vpnIp,
            'radius_secret' => trim((string) ($validated['radius_secret'] ?? '')) ?: ('rad-'.Str::lower(Str::random(10))),
            'service_type' => $validated['service_type'],
            'coa_port' => (int) $validated['coa_port'],
            'api_port' => (int) ($validated['api_port'] ?? 8728),
            'api_username' => trim((string) ($validated['api_username'] ?? '')) ?: 'admin',
            'api_password' => ($validated['api_password'] ?? null) ?: null,
            'nat_api_enabled' => $natApiEnabled,
            'nat_api_port' => $natApiPort,
            'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
            'is_active' => true,
            'synced_to_chr' => false,
        ];

        if ($protocol === 'wireguard') {
            $kp = $this->vpnService->generateWireGuardKeypair();
            $peerData['wg_private_key'] = $kp['private'];
            $peerData['wg_public_key'] = $kp['public'];
        } else {
            $slug = Str::slug($peerData['name'], '-');
            $peerData['ppp_username'] = 'vpn-'.substr($slug ?: 'branch', 0, 24).'-'.Str::lower(Str::random(4));
            $peerData['ppp_password'] = Str::random(16);
        }

        $peer = VpnPeer::create($peerData);

        $notes = [];
        $warnings = [];

        if ((bool) ($validated['sync_chr'] ?? true)) {
            try {
                $this->vpnService->syncPeerToChr($hub, $peer);
                $notes[] = 'tersinkron ke MikroTik CHR';
            } catch (Throwable $e) {
                $warnings[] = 'gagal sync peer ke CHR ('.$e->getMessage().')';
            }
        }

        if ((bool) ($validated['register_nas'] ?? true)) {
            try {
                $reg = $this->vpnService->registerPeerAsRouterAndNas($hub, $peer);
                $notes[] = 'terdaftar otomatis di Router & NAS FreeRADIUS';
                if ($reg['profiles_created'] > 0) {
                    $notes[] = "{$reg['profiles_created']} profil sistem otomatis ditambahkan ke MikroTik cabang";
                }
                if (! empty($reg['profiles_error'])) {
                    $notes[] = 'profil sudah disiapkan di tombol Script (atau klik Sync setelah VPN cabang aktif)';
                }
            } catch (Throwable $e) {
                $warnings[] = 'gagal daftar ke Router & NAS ('.$e->getMessage().')';
            }
        }

        $suffix = ! empty($notes) ? ' & '.implode(' + ', $notes) : '';

        if (! empty($warnings)) {
            return redirect()
                ->route('radius.vpn')
                ->with('warning', "Router cabang \"{$peer->name}\" ({$peer->vpn_ip}) dibuat{$suffix}, namun: ".implode('; ', $warnings));
        }

        return redirect()
            ->route('radius.vpn')
            ->with('success', "Router cabang \"{$peer->name}\" ({$peer->vpn_ip}) berhasil ditambahkan{$suffix}. Buka tombol Script untuk copy-paste ke MikroTik cabang.");
    }

    public function syncPeer(VpnPeer $peer): RedirectResponse
    {
        $hub = $peer->hub;
        if (! $hub) {
            return redirect()->route('radius.vpn')->with('error', 'VPN Hub tidak ditemukan.');
        }

        try {
            $this->vpnService->syncPeerToChr($hub, $peer);
            $reg = $this->vpnService->registerPeerAsRouterAndNas($hub, $peer);

            $profileNote = $reg['profiles_created'] > 0
                ? " & {$reg['profiles_created']} profil sistem ditambahkan ke MikroTik cabang"
                : '';

            if (! empty($reg['profiles_error'])) {
                return redirect()
                    ->route('radius.vpn')
                    ->with('warning', "Peer \"{$peer->name}\" ({$peer->vpn_ip}) tersinkron ke CHR & NAS FreeRADIUS, namun push profil ke MikroTik cabang gagal ({$reg['profiles_error']}).");
            }

            return redirect()
                ->route('radius.vpn')
                ->with('success', "Peer \"{$peer->name}\" ({$peer->vpn_ip}) berhasil disinkronkan ke CHR & NAS FreeRADIUS{$profileNote}.");
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.vpn')
                ->with('error', "Gagal sync peer \"{$peer->name}\": ".$e->getMessage());
        }
    }

    public function peerScript(VpnPeer $peer): JsonResponse
    {
        $hub = $peer->hub;
        if (! $hub) {
            return response()->json(['ok' => false, 'message' => 'VPN Hub tidak ditemukan.'], 404);
        }

        return response()->json([
            'ok' => true,
            'peer_name' => $peer->name,
            'protocol' => $peer->protocol,
            'vpn_ip' => $peer->vpn_ip,
            'server_vpn_ip' => $hub->server_vpn_ip,
            'script' => $this->vpnService->generateBranchScript($hub, $peer),
        ]);
    }

    public function destroyPeer(VpnPeer $peer): RedirectResponse
    {
        $hub = $peer->hub;
        $name = $peer->name;
        $vpnIp = $peer->vpn_ip;

        // Block deletion if this branch router is still registered in Router & NAS (must delete in NAS first while VPN is up!)
        $existsInRouters = ($peer->router_id !== null && Router::query()->whereKey($peer->router_id)->exists())
            || Router::query()->where('host', $vpnIp)->exists();

        $existsInNas = false;
        try {
            $existsInNas = Nas::query()->where('nasname', $vpnIp)->exists();
        } catch (Throwable) {
            // Non-fatal if RADIUS DB offline
        }

        if ($existsInRouters || $existsInNas) {
            return redirect()
                ->route('radius.vpn')
                ->with('error', "Tunnel VPN \"{$name}\" ({$vpnIp}) tidak dapat dihapus karena masih terdaftar di menu Router & NAS. Hapus dulu di menu Router & NAS agar profil & RADIUS di MikroTik dibersihkan, lalu hapus tunnel VPN di sini.");
        }

        $notes = [];
        $warnings = [];

        if ($hub) {
            // 1. Clean up VPN client & static routes on the branch MikroTik FIRST while tunnel is still active
            if (! app()->runningUnitTests()) {
                $clientRes = $this->vpnService->cleanupBranchClientVpn($hub, $peer);
                if ($clientRes['cleaned']) {
                    $notes[] = sprintf(
                        'konfigurasi VPN (%d) & route (%d) di MikroTik cabang dihapus',
                        $clientRes['removed_vpn'],
                        $clientRes['removed_routes']
                    );
                } elseif (! empty($clientRes['error'])) {
                    $warnings[] = 'pembersihan VPN/route di MikroTik cabang gagal ('.$clientRes['error'].')';
                }
            }

            // 2. Remove peer + DST-NAT rule from MikroTik CHR
            try {
                if (! app()->runningUnitTests()) {
                    $this->vpnService->removePeerFromChr($hub, $peer);
                    $notes[] = 'peer & DST-NAT dihapus dari CHR';
                }
            } catch (Throwable $e) {
                $warnings[] = 'gagal hapus peer di CHR ('.$e->getMessage().')';
            }
        }

        $peer->delete();

        $suffix = ! empty($notes) ? ' & '.implode(' + ', $notes) : '';

        if (! empty($warnings)) {
            return redirect()
                ->route('radius.vpn')
                ->with('warning', "Tunnel VPN \"{$name}\" ({$vpnIp}) dihapus dari panel{$suffix}, namun: ".implode('; ', $warnings));
        }

        return redirect()
            ->route('radius.vpn')
            ->with('success', "Tunnel VPN \"{$name}\" ({$vpnIp}) berhasil dihapus{$suffix}.");
    }
}
