<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Models\Radius\Nas;
use App\Models\Router;
use App\Models\VpnHub;
use App\Models\VpnPeer;
use App\Models\VpnPortForward;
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
        $hub = VpnHub::query()
            ->with([
                'peers.router:id,name,host',
                'peers.portForwards',
                'portForwards.peer:id,name,vpn_ip,purpose,protocol',
            ])
            ->orderBy('id')
            ->first();

        $hubData = null;
        $peersData = [];
        $remotePeersData = [];
        $portForwardsData = [];
        $nextVpnIp = '10.99.0.10';
        $nextNatApiPort = 18701;
        $nextPorts = [
            'winbox' => 18291,
            'webfig' => 18080,
            'api' => 18701,
            'ssh' => 18022,
            'custom' => 18500,
        ];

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

            $mapPeer = static fn (VpnPeer $p): array => [
                'id' => $p->id,
                'purpose' => $p->purpose ?: 'radius',
                'name' => $p->name,
                'protocol' => $p->protocol,
                'vpn_ip' => $p->vpn_ip,
                'wg_public_key' => $p->wg_public_key,
                'ppp_username' => $p->ppp_username,
                'radius_secret' => $p->radius_secret,
                'service_type' => $p->service_type,
                'api_port' => (int) $p->api_port,
                'api_username' => $p->api_username,
                'has_api_password' => ! empty($p->api_password),
                'has_ppp_password' => ! empty($p->ppp_password),
                'nat_api_enabled' => (bool) $p->nat_api_enabled,
                'nat_api_port' => $p->nat_api_port ? (int) $p->nat_api_port : null,
                'coa_port' => (int) $p->coa_port,
                'synced_to_chr' => (bool) $p->synced_to_chr,
                'profiles_synced' => $p->profiles_synced_at !== null,
                'profiles_synced_at' => $p->profiles_synced_at?->toIso8601String(),
                'is_active' => (bool) $p->is_active,
                'notes' => $p->notes,
                'router_id' => $p->router_id,
                'router_name' => $p->router?->name,
                'in_nas' => $p->router_id !== null
                    || isset($routerHosts[$p->vpn_ip])
                    || isset($nasHosts[$p->vpn_ip]),
                'port_forwards' => $p->portForwards->map(static fn (VpnPortForward $pf): array => [
                    'id' => $pf->id,
                    'label' => $pf->label,
                    'service_preset' => $pf->service_preset,
                    'protocol' => $pf->protocol,
                    'public_port' => (int) $pf->public_port,
                    'target_ip' => $pf->target_ip,
                    'target_port' => (int) $pf->target_port,
                    'is_active' => (bool) $pf->is_active,
                    'synced_to_chr' => (bool) $pf->synced_to_chr,
                ])->values()->all(),
            ];

            foreach ($hub->peers as $peer) {
                $mapped = $mapPeer($peer);
                if (($peer->purpose ?: 'radius') === 'remote') {
                    $remotePeersData[] = $mapped;
                } else {
                    $peersData[] = $mapped;
                }
            }

            $portForwardsData = $hub->portForwards->map(static fn (VpnPortForward $pf): array => [
                'id' => $pf->id,
                'vpn_peer_id' => $pf->vpn_peer_id,
                'peer_name' => $pf->peer?->name ?? '-',
                'peer_vpn_ip' => $pf->peer?->vpn_ip ?? $pf->target_ip,
                'peer_purpose' => $pf->peer?->purpose ?? 'radius',
                'peer_protocol' => $pf->peer?->protocol ?? 'wireguard',
                'label' => $pf->label,
                'service_preset' => $pf->service_preset,
                'protocol' => $pf->protocol,
                'public_port' => (int) $pf->public_port,
                'target_ip' => $pf->target_ip,
                'target_port' => (int) $pf->target_port,
                'is_active' => (bool) $pf->is_active,
                'synced_to_chr' => (bool) $pf->synced_to_chr,
                'notes' => $pf->notes,
            ])->values()->all();

            try {
                $nextVpnIp = $this->vpnService->nextAvailableVpnIp($hub);
            } catch (Throwable) {
                $nextVpnIp = '10.99.0.10';
            }

            foreach (array_keys($nextPorts) as $preset) {
                try {
                    $nextPorts[$preset] = $this->vpnService->nextAvailablePublicPort($hub, $preset, 'tcp');
                } catch (Throwable) {
                }
            }
            $nextNatApiPort = $nextPorts['api'];
        }

        return Inertia::render('Radius/VpnTunnel', [
            'hub' => $hubData,
            'peers' => $peersData,
            'remotePeers' => $remotePeersData,
            'portForwards' => $portForwardsData,
            'nextVpnIp' => $nextVpnIp,
            'nextNatApiPort' => $nextNatApiPort,
            'nextPorts' => $nextPorts,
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
            'radius_secret' => ['nullable', 'string', 'max:60'],
            'service_type' => ['required', 'in:hotspot,pppoe,both'],
            'coa_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'api_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'api_username' => ['nullable', 'string', 'max:120'],
            'api_password' => ['nullable', 'string', 'max:255'],
            'nat_api_enabled' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
            'sync_chr' => ['boolean'],
            'register_nas' => ['boolean'],
        ]);

        // Always system-allocated to prevent IP & CHR public port collisions
        try {
            $vpnIp = $this->vpnService->nextAvailableVpnIp($hub);
        } catch (Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        $natApiEnabled = (bool) ($validated['nat_api_enabled'] ?? true);
        $natApiPort = $natApiEnabled ? $this->vpnService->nextAvailableNatApiPort($hub) : null;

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
                    $notes[] = 'profil akan otomatis di-push sistem begitu VPN cabang terhubung';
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

    /**
     * Create a standalone VPN Remote account (outside RADIUS) with optional preset DST-NAT ports (Winbox/WebFig/API/SSH).
     */
    public function storeRemotePeer(Request $request): RedirectResponse
    {
        $hub = VpnHub::query()->orderBy('id')->first();
        if (! $hub) {
            return redirect()
                ->route('radius.vpn')
                ->with('error', 'Simpan & sync konfigurasi VPN Hub CHR terlebih dahulu.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'protocol' => ['required', 'in:wireguard,l2tp,sstp'],
            'ppp_username' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._-]+$/'],
            'ppp_password' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'sync_chr' => ['boolean'],
            'preset_winbox' => ['boolean'],
            'preset_webfig' => ['boolean'],
            'preset_api' => ['boolean'],
            'preset_ssh' => ['boolean'],
            'custom_label' => ['nullable', 'string', 'max:80'],
            'custom_target_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
        ]);

        // Always system-allocated so VPN IP never collides
        try {
            $vpnIp = $this->vpnService->nextAvailableVpnIp($hub);
        } catch (Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        $protocol = $validated['protocol'];
        $peerData = [
            'vpn_hub_id' => $hub->id,
            'purpose' => 'remote',
            'name' => trim($validated['name']),
            'protocol' => $protocol,
            'vpn_ip' => $vpnIp,
            'radius_secret' => 'remote-only',
            'service_type' => 'both',
            'coa_port' => 3799,
            'api_port' => 8728,
            'nat_api_enabled' => false,
            'nat_api_port' => null,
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
            $peerData['ppp_username'] = trim((string) ($validated['ppp_username'] ?? ''))
                ?: ('rem-'.substr($slug ?: 'client', 0, 22).'-'.Str::lower(Str::random(4)));
            $peerData['ppp_password'] = trim((string) ($validated['ppp_password'] ?? '')) ?: Str::random(14);
        }

        $peer = VpnPeer::create($peerData);

        $notes = [];
        $warnings = [];
        $syncChr = (bool) ($validated['sync_chr'] ?? true);

        if ($syncChr) {
            try {
                $this->vpnService->syncPeerToChr($hub, $peer);
                $notes[] = 'akun VPN tersinkron ke CHR';
            } catch (Throwable $e) {
                $warnings[] = 'gagal sync akun VPN ke CHR ('.$e->getMessage().')';
            }
        }

        // Create selected preset DST-NAT port forwards (Winbox, WebFig, API, SSH, Custom)
        $presets = [];
        if ((bool) ($validated['preset_winbox'] ?? false)) {
            $presets[] = ['preset' => 'winbox', 'label' => 'Winbox', 'target_port' => 8291, 'public_port' => null];
        }
        if ((bool) ($validated['preset_webfig'] ?? false)) {
            $presets[] = ['preset' => 'webfig', 'label' => 'WebFig', 'target_port' => 80, 'public_port' => null];
        }
        if ((bool) ($validated['preset_api'] ?? false)) {
            $presets[] = ['preset' => 'api', 'label' => 'RouterOS API', 'target_port' => 8728, 'public_port' => null];
        }
        if ((bool) ($validated['preset_ssh'] ?? false)) {
            $presets[] = ['preset' => 'ssh', 'label' => 'SSH', 'target_port' => 22, 'public_port' => null];
        }
        if (! empty($validated['custom_target_port'])) {
            $presets[] = [
                'preset' => 'custom',
                'label' => trim((string) ($validated['custom_label'] ?? '')) ?: ('Port '.$validated['custom_target_port']),
                'target_port' => (int) $validated['custom_target_port'],
            ];
        }

        $createdForwards = 0;
        foreach ($presets as $pCfg) {
            $pubPort = $this->vpnService->nextAvailablePublicPort($hub, $pCfg['preset'], 'tcp');
            $pf = VpnPortForward::create([
                'vpn_hub_id' => $hub->id,
                'vpn_peer_id' => $peer->id,
                'label' => $pCfg['label'],
                'service_preset' => $pCfg['preset'],
                'protocol' => 'tcp',
                'public_port' => $pubPort,
                'target_ip' => $peer->vpn_ip,
                'target_port' => $pCfg['target_port'],
                'is_active' => true,
                'synced_to_chr' => false,
            ]);
            $createdForwards++;

            if ($syncChr) {
                try {
                    $this->vpnService->syncPortForwardToChr($hub, $pf);
                } catch (Throwable $e) {
                    $warnings[] = "DST-NAT {$pf->label} ({$pf->public_port}) gagal sync (".$e->getMessage().')';
                }
            }
        }

        if ($createdForwards > 0) {
            $notes[] = "{$createdForwards} port DST-NAT dibuat";
        }

        $suffix = ! empty($notes) ? ' & '.implode(' + ', $notes) : '';

        if (! empty($warnings)) {
            return redirect()
                ->route('radius.vpn')
                ->with('warning', "Akun VPN Remote \"{$peer->name}\" ({$peer->vpn_ip}) dibuat{$suffix}, namun: ".implode('; ', $warnings));
        }

        return redirect()
            ->route('radius.vpn')
            ->with('success', "Akun VPN Remote \"{$peer->name}\" ({$peer->vpn_ip}) berhasil dibuat{$suffix}.");
    }

    public function updatePeer(Request $request, VpnPeer $peer): RedirectResponse
    {
        $hub = $peer->hub;
        if (! $hub) {
            return redirect()->route('radius.vpn')->with('error', 'VPN Hub tidak ditemukan.');
        }

        $isRemote = ($peer->purpose ?: 'radius') === 'remote';
        $notes = [];
        $warnings = [];
        $oldPppUsername = $peer->ppp_username;

        if ($isRemote) {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:120'],
                'ppp_username' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._-]+$/'],
                'ppp_password' => ['nullable', 'string', 'max:120'],
                'notes' => ['nullable', 'string', 'max:500'],
                'sync_chr' => ['boolean'],
            ]);

            $update = [
                'name' => trim($validated['name']),
                'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
            ];

            if ($peer->protocol !== 'wireguard') {
                $newUsername = trim((string) ($validated['ppp_username'] ?? ''));
                if ($newUsername !== '' && $newUsername !== $peer->ppp_username) {
                    $exists = $hub->peers()
                        ->where('id', '!=', $peer->id)
                        ->where('ppp_username', $newUsername)
                        ->exists();
                    if ($exists) {
                        return redirect()->back()->withErrors([
                            'ppp_username' => "Username PPP \"{$newUsername}\" sudah digunakan akun lain.",
                        ]);
                    }
                    $update['ppp_username'] = $newUsername;
                }
                if (! empty($validated['ppp_password'])) {
                    $update['ppp_password'] = trim((string) $validated['ppp_password']);
                }
            }

            $peer->update($update);
            $peer = $peer->fresh();

            if ((bool) ($validated['sync_chr'] ?? true) && ! app()->runningUnitTests()) {
                try {
                    $this->vpnService->syncPeerToChr($hub, $peer, $oldPppUsername);
                    $notes[] = 'tersinkron ke CHR';
                } catch (Throwable $e) {
                    $warnings[] = 'gagal sync ke CHR ('.$e->getMessage().')';
                }
            }
        } else {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:120'],
                'radius_secret' => ['nullable', 'string', 'max:60'],
                'service_type' => ['required', 'in:hotspot,pppoe,both'],
                'coa_port' => ['required', 'integer', 'min:1', 'max:65535'],
                'api_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
                'api_username' => ['nullable', 'string', 'max:120'],
                'api_password' => ['nullable', 'string', 'max:255'],
                'nat_api_enabled' => ['boolean'],
                'notes' => ['nullable', 'string', 'max:500'],
                'sync_chr' => ['boolean'],
            ]);

            $natEnabled = (bool) ($validated['nat_api_enabled'] ?? false);
            $natPort = $peer->nat_api_port;
            if ($natEnabled && ! $natPort) {
                $natPort = $this->vpnService->nextAvailableNatApiPort($hub);
            } elseif (! $natEnabled) {
                $natPort = null;
            }

            $update = [
                'name' => trim($validated['name']),
                'service_type' => $validated['service_type'],
                'coa_port' => (int) $validated['coa_port'],
                'api_port' => (int) ($validated['api_port'] ?? 8728),
                'api_username' => trim((string) ($validated['api_username'] ?? '')) ?: 'admin',
                'nat_api_enabled' => $natEnabled,
                'nat_api_port' => $natPort,
                'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
            ];

            $secret = trim((string) ($validated['radius_secret'] ?? ''));
            if ($secret !== '') {
                $update['radius_secret'] = $secret;
            }
            if (! empty($validated['api_password'])) {
                $update['api_password'] = (string) $validated['api_password'];
            }

            $peer->update($update);
            $peer = $peer->fresh();

            if ((bool) ($validated['sync_chr'] ?? true) && ! app()->runningUnitTests()) {
                try {
                    $this->vpnService->syncPeerToChr($hub, $peer);
                    $notes[] = 'tersinkron ke CHR';
                } catch (Throwable $e) {
                    $warnings[] = 'gagal sync ke CHR ('.$e->getMessage().')';
                }
            }

            // Keep Router & FreeRADIUS NAS synchronized if already registered
            $hasRouter = ($peer->router_id !== null && Router::query()->whereKey($peer->router_id)->exists())
                || Router::query()->where('host', $peer->vpn_ip)->exists();
            if ($hasRouter) {
                try {
                    $this->vpnService->registerPeerAsRouterAndNas($hub, $peer);
                    $notes[] = 'Router & NAS diperbarui';
                } catch (Throwable $e) {
                    $warnings[] = 'gagal update Router & NAS ('.$e->getMessage().')';
                }
            }
        }

        $suffix = ! empty($notes) ? ' ('.implode(' + ', $notes).')' : '';
        $kind = $isRemote ? 'Akun VPN Remote' : 'Router cabang';

        if (! empty($warnings)) {
            return redirect()
                ->route('radius.vpn')
                ->with('warning', "{$kind} \"{$peer->name}\" diperbarui{$suffix}, namun: ".implode('; ', $warnings));
        }

        return redirect()
            ->route('radius.vpn')
            ->with('success', "{$kind} \"{$peer->name}\" ({$peer->vpn_ip}) berhasil diperbarui{$suffix}.");
    }

    public function togglePeer(VpnPeer $peer): RedirectResponse
    {
        $hub = $peer->hub;
        $nextState = ! (bool) $peer->is_active;

        if ($hub && ! app()->runningUnitTests()) {
            try {
                $this->vpnService->togglePeerOnChr($hub, $peer, $nextState);
            } catch (Throwable $e) {
                return redirect()
                    ->route('radius.vpn')
                    ->with('error', "Gagal mengubah status VPN \"{$peer->name}\" di CHR: ".$e->getMessage());
            }
        } else {
            $peer->update(['is_active' => $nextState]);
        }

        $label = $nextState ? 'diaktifkan' : 'dinonaktifkan';

        return redirect()
            ->route('radius.vpn')
            ->with('success', "VPN \"{$peer->name}\" ({$peer->vpn_ip}) berhasil {$label}.");
    }

    public function storePortForward(Request $request): RedirectResponse
    {
        $hub = VpnHub::query()->orderBy('id')->first();
        if (! $hub) {
            return redirect()->route('radius.vpn')->with('error', 'VPN Hub CHR belum dikonfigurasi.');
        }

        $validated = $request->validate([
            'vpn_peer_id' => ['required', 'integer', 'exists:vpn_peers,id'],
            'service_preset' => ['required', 'in:winbox,webfig,api,ssh,custom'],
            'label' => ['required', 'string', 'max:80'],
            'protocol' => ['required', 'in:tcp,udp'],
            'target_ip' => ['nullable', 'ip'],
            'target_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'notes' => ['nullable', 'string', 'max:255'],
            'sync_chr' => ['boolean'],
        ]);

        $peer = VpnPeer::query()->where('vpn_hub_id', $hub->id)->findOrFail($validated['vpn_peer_id']);
        $proto = $validated['protocol'];
        // Always randomly assigned by the system to prevent CHR port collisions
        $publicPort = $this->vpnService->nextAvailablePublicPort($hub, $validated['service_preset'], $proto);

        $pf = VpnPortForward::create([
            'vpn_hub_id' => $hub->id,
            'vpn_peer_id' => $peer->id,
            'label' => trim($validated['label']),
            'service_preset' => $validated['service_preset'],
            'protocol' => $proto,
            'public_port' => $publicPort,
            'target_ip' => trim((string) ($validated['target_ip'] ?? '')) ?: $peer->vpn_ip,
            'target_port' => (int) $validated['target_port'],
            'is_active' => true,
            'synced_to_chr' => false,
            'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
        ]);

        if ((bool) ($validated['sync_chr'] ?? true) && ! app()->runningUnitTests()) {
            try {
                $this->vpnService->syncPortForwardToChr($hub, $pf);
            } catch (Throwable $e) {
                return redirect()
                    ->route('radius.vpn')
                    ->with('warning', "Rule DST-NAT {$pf->label} (:{$pf->public_port}) disimpan di panel, namun gagal push ke CHR: ".$e->getMessage());
            }
        }

        return redirect()
            ->route('radius.vpn')
            ->with('success', "Rule DST-NAT {$pf->label} ({$hub->public_host}:{$pf->public_port} → {$pf->target_ip}:{$pf->target_port}) berhasil ditambahkan di CHR.");
    }

    public function updatePortForward(Request $request, VpnPortForward $portForward): RedirectResponse
    {
        $hub = $portForward->hub;
        if (! $hub) {
            return redirect()->route('radius.vpn')->with('error', 'VPN Hub CHR belum dikonfigurasi.');
        }

        $validated = $request->validate([
            'service_preset' => ['required', 'in:winbox,webfig,api,ssh,custom'],
            'label' => ['required', 'string', 'max:80'],
            'protocol' => ['required', 'in:tcp,udp'],
            'target_ip' => ['nullable', 'ip'],
            'target_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'notes' => ['nullable', 'string', 'max:255'],
            'sync_chr' => ['boolean'],
        ]);

        $newProto = $validated['protocol'];
        $publicPort = (int) $portForward->public_port;

        // Keep system-assigned public port; re-randomize only if protocol changed and collides
        if ($newProto !== $portForward->protocol) {
            $taken = $hub->portForwards()
                ->where('id', '!=', $portForward->id)
                ->where('protocol', $newProto)
                ->where('public_port', $publicPort)
                ->exists();
            if (! $taken && $newProto === 'tcp') {
                $taken = $hub->peers()->where('nat_api_port', $publicPort)->exists();
            }
            if ($taken) {
                $publicPort = $this->vpnService->nextAvailablePublicPort($hub, $validated['service_preset'], $newProto);
            }
        }

        $peer = $portForward->peer;
        $targetIp = trim((string) ($validated['target_ip'] ?? '')) ?: ($peer?->vpn_ip ?: $portForward->target_ip);

        $portForward->update([
            'service_preset' => $validated['service_preset'],
            'label' => trim($validated['label']),
            'protocol' => $newProto,
            'public_port' => $publicPort,
            'target_ip' => $targetIp,
            'target_port' => (int) $validated['target_port'],
            'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
        ]);

        $pf = $portForward->fresh();

        if ((bool) ($validated['sync_chr'] ?? true) && ! app()->runningUnitTests()) {
            try {
                $this->vpnService->syncPortForwardToChr($hub, $pf);
            } catch (Throwable $e) {
                return redirect()
                    ->route('radius.vpn')
                    ->with('warning', "Rule DST-NAT {$pf->label} (:{$pf->public_port}) diperbarui di panel, namun gagal push ke CHR: ".$e->getMessage());
            }
        }

        return redirect()
            ->route('radius.vpn')
            ->with('success', "Rule DST-NAT {$pf->label} ({$hub->public_host}:{$pf->public_port} → {$pf->target_ip}:{$pf->target_port}) berhasil diperbarui.");
    }

    public function togglePortForward(VpnPortForward $portForward): RedirectResponse
    {
        $hub = $portForward->hub;
        $portForward->update(['is_active' => ! (bool) $portForward->is_active]);

        if ($hub && ! app()->runningUnitTests()) {
            try {
                $this->vpnService->syncPortForwardToChr($hub, $portForward->fresh());
            } catch (Throwable $e) {
                return redirect()
                    ->route('radius.vpn')
                    ->with('warning', 'Status rule disimpan di panel, namun gagal update di CHR: '.$e->getMessage());
            }
        }

        $state = $portForward->is_active ? 'diaktifkan' : 'dinonaktifkan';

        return redirect()
            ->route('radius.vpn')
            ->with('success', "DST-NAT {$portForward->label} (:{$portForward->public_port}) berhasil {$state}.");
    }

    public function destroyPortForward(VpnPortForward $portForward): RedirectResponse
    {
        $hub = $portForward->hub;
        $label = $portForward->label;
        $pubPort = $portForward->public_port;
        $warning = null;

        if ($hub && ! app()->runningUnitTests()) {
            try {
                $this->vpnService->removePortForwardFromChr($hub, $portForward);
            } catch (Throwable $e) {
                $warning = $e->getMessage();
            }
        }

        $portForward->delete();

        if ($warning) {
            return redirect()
                ->route('radius.vpn')
                ->with('warning', "DST-NAT {$label} (:{$pubPort}) dihapus dari panel, namun gagal hapus di CHR: {$warning}");
        }

        return redirect()
            ->route('radius.vpn')
            ->with('success', "Rule DST-NAT {$label} (:{$pubPort}) berhasil dihapus dari panel & MikroTik CHR.");
    }

    public function syncPeer(VpnPeer $peer): RedirectResponse
    {
        $hub = $peer->hub;
        if (! $hub) {
            return redirect()->route('radius.vpn')->with('error', 'VPN Hub tidak ditemukan.');
        }

        try {
            $this->vpnService->syncPeerToChr($hub, $peer);

            $pfSynced = 0;
            foreach ($peer->portForwards()->get() as $pf) {
                $this->vpnService->syncPortForwardToChr($hub, $pf);
                $pfSynced++;
            }

            if (($peer->purpose ?: 'radius') === 'remote') {
                $pfNote = $pfSynced > 0 ? " + {$pfSynced} rule DST-NAT" : '';

                return redirect()
                    ->route('radius.vpn')
                    ->with('success', "Akun VPN Remote \"{$peer->name}\" ({$peer->vpn_ip}) berhasil disinkronkan ke CHR{$pfNote}.");
            }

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
            'peer_id' => $peer->id,
            'purpose' => $peer->purpose ?: 'radius',
            'peer_name' => $peer->name,
            'protocol' => $peer->protocol,
            'vpn_ip' => $peer->vpn_ip,
            'server_vpn_ip' => $hub->server_vpn_ip,
            'profiles_synced' => $peer->profiles_synced_at !== null,
            'script' => $this->vpnService->generateBranchScript($hub, $peer),
        ]);
    }

    public function autoSyncPeerProfiles(VpnPeer $peer): JsonResponse
    {
        if (app()->runningUnitTests()) {
            $peer->update(['profiles_synced_at' => now()]);

            return response()->json([
                'ok' => true,
                'synced' => true,
                'created' => 0,
                'existing' => 0,
                'checked' => 0,
                'message' => 'Profil tersinkronisasi.',
            ]);
        }

        $res = $this->vpnService->tryAutoSyncPeerProfiles($peer);

        if ($res['synced']) {
            $msg = $res['created'] > 0
                ? "VPN terhubung! {$res['created']} profil otomatis di-push ke MikroTik {$peer->name}."
                : "VPN terhubung! Semua profil di MikroTik {$peer->name} sudah sinkron.";

            return response()->json([
                'ok' => true,
                'synced' => true,
                'created' => $res['created'],
                'existing' => $res['existing'],
                'checked' => $res['checked'],
                'message' => $msg,
            ]);
        }

        return response()->json([
            'ok' => false,
            'synced' => false,
            'created' => 0,
            'existing' => 0,
            'checked' => $res['checked'],
            'message' => 'Menunggu VPN cabang terhubung...',
            'error' => $res['error'],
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
            // 1. Clean up VPN client & static routes on the branch MikroTik FIRST while tunnel is still active (RADIUS branch peers)
            if (($peer->purpose ?: 'radius') !== 'remote' && ! app()->runningUnitTests()) {
                $clientRes = $this->vpnService->cleanupBranchClientVpn($hub, $peer);
                if ($clientRes['cleaned']) {
                    $notes[] = 'pembersihan VPN & route di MikroTik cabang dijadwalkan otomatis (~2 detik)';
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
