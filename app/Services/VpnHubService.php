<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Radius\Nas;
use App\Models\Router;
use App\Models\VpnHub;
use App\Models\VpnPeer;
use App\Models\VpnPortForward;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RouterOS\Query;
use RuntimeException;
use Throwable;

class VpnHubService
{
    public function __construct(
        private readonly MikrotikProfileSyncService $profileSync,
    ) {}
    /**
     * Generate a cryptographically valid WireGuard X25519 keypair (works on Linux, Windows, with or without sodium/wg).
     *
     * @return array{private: string, public: string}
     */
    public function generateWireGuardKeypair(): array
    {
        // 1. Prefer native PHP libsodium when loaded (Ubuntu/Debian standard)
        if (function_exists('sodium_crypto_scalarmult_base')) {
            $privBytes = random_bytes(32);
            $privBytes[0] = chr(ord($privBytes[0]) & 248);
            $privBytes[31] = chr((ord($privBytes[31]) & 127) | 64);
            $pubBytes = sodium_crypto_scalarmult_base($privBytes);

            return [
                'private' => base64_encode($privBytes),
                'public' => base64_encode($pubBytes),
            ];
        }

        // 2. Use `wg` CLI if available on Linux
        if (PHP_OS_FAMILY === 'Linux' && is_executable('/usr/bin/wg')) {
            $gen = Process::timeout(5)->run(['/usr/bin/wg', 'genkey']);
            $priv = trim($gen->output());
            if ($gen->successful() && $priv !== '') {
                $pubRes = Process::timeout(5)->input($priv."\n")->run(['/usr/bin/wg', 'pubkey']);
                $pub = trim($pubRes->output());
                if ($pubRes->successful() && $pub !== '') {
                    return ['private' => $priv, 'public' => $pub];
                }
            }
        }

        // 3. Pure-PHP RFC 7748 Curve25519 scalar multiplication fallback (uses bcmath, works everywhere)
        $privBytes = random_bytes(32);
        $privBytes[0] = chr(ord($privBytes[0]) & 248);
        $privBytes[31] = chr((ord($privBytes[31]) & 127) | 64);
        $pubBytes = $this->x25519Base($privBytes);

        return [
            'private' => base64_encode($privBytes),
            'public' => base64_encode($pubBytes),
        ];
    }

    /**
     * Allocate the next free static IP inside the Hub's VPN subnet (starting at .10).
     */
    public function nextAvailableVpnIp(VpnHub $hub): string
    {
        $subnetParts = explode('/', (string) $hub->subnet, 2);
        $netLong = ip2long($subnetParts[0] ?? '10.99.0.0');
        $prefix = $hub->cidrPrefix();

        if ($netLong === false) {
            $netLong = ip2long('10.99.0.0');
            $prefix = 24;
        }

        $mask = (-1 << (32 - $prefix)) & 0xFFFFFFFF;
        $network = $netLong & $mask;
        $broadcast = $network | (~$mask & 0xFFFFFFFF);

        $used = array_flip(array_filter(array_merge(
            [$hub->hub_vpn_ip, $hub->server_vpn_ip],
            $hub->peers()->pluck('vpn_ip')->all()
        )));

        $start = min($network + 10, $broadcast - 1);
        for ($ip = $start; $ip < $broadcast; $ip++) {
            $candidate = long2ip($ip);
            if (! isset($used[$candidate])) {
                return $candidate;
            }
        }

        for ($ip = $network + 3; $ip < $start; $ip++) {
            $candidate = long2ip($ip);
            if (! isset($used[$candidate])) {
                return $candidate;
            }
        }

        throw new RuntimeException("Subnet VPN {$hub->subnet} penuh, tidak ada IP kosong tersisa.");
    }

    /**
     * Allocate a random free public DST-NAT port on CHR (range 20000–59999),
     * avoiding collisions across `vpn_port_forwards`, `vpn_peers.nat_api_port`,
     * and the Hub's own API / WireGuard ports.
     */
    public function nextAvailablePublicPort(VpnHub $hub, string $preset = 'custom', string $protocol = 'tcp'): int
    {
        $minPort = 20000;
        $maxPort = 59999;

        $usedPf = $hub->portForwards()
            ->where('protocol', $protocol)
            ->pluck('public_port')
            ->map(static fn ($p) => (int) $p)
            ->all();

        $usedApi = $protocol === 'tcp'
            ? $hub->peers()
                ->whereNotNull('nat_api_port')
                ->pluck('nat_api_port')
                ->map(static fn ($p) => (int) $p)
                ->all()
            : [];

        $reserved = array_filter([
            $protocol === 'tcp' ? (int) ($hub->api_port ?: 0) : 0,
            $protocol === 'udp' ? (int) ($hub->wg_port ?: 0) : 0,
        ]);

        $used = array_flip(array_merge($usedPf, $usedApi, $reserved));

        // Pick a truly random unused port first
        for ($attempt = 0; $attempt < 500; $attempt++) {
            $candidate = random_int($minPort, $maxPort);
            if (! isset($used[$candidate])) {
                return $candidate;
            }
        }

        // Deterministic fallback scan from a random offset if range is heavily saturated
        $offset = random_int($minPort, $maxPort);
        $span = $maxPort - $minPort + 1;
        for ($i = 0; $i < $span; $i++) {
            $port = $minPort + (($offset - $minPort + $i) % $span);
            if (! isset($used[$port])) {
                return $port;
            }
        }

        throw new RuntimeException('Tidak ada port DST-NAT kosong tersisa di CHR.');
    }

    /**
     * Allocate the next free public DST-NAT TCP port on CHR for forwarding RouterOS API to a branch peer.
     */
    public function nextAvailableNatApiPort(VpnHub $hub, int $startPort = 18701): int
    {
        return $this->nextAvailablePublicPort($hub, 'api', 'tcp');
    }

    /**
     * Push VPN Hub configuration to the public MikroTik CHR via RouterOS API.
     * Supports WireGuard (ROS v7) and L2TP/SSTP (ROS v6 & v7) simultaneously.
     *
     * @return array{ok: bool, notes: array<int, string>, warnings: array<int, string>, chr_wg_public_key: ?string}
     */
    public function setupChrHub(VpnHub $hub): array
    {
        $mt = $this->chrMikrotikService($hub);
        $client = $mt->client();

        $notes = [];
        $warnings = [];
        $prefix = $hub->cidrPrefix();
        $chrWgPubKey = $hub->chr_wg_public_key;

        // 1. Setup WireGuard interface + IP + VM Server peer + UDP firewall (ROS v7)
        $wgAvailable = false;
        try {
            $wgName = trim($hub->wg_interface ?: 'wg-radiusops');
            $wgPort = (int) ($hub->wg_port ?: 51820);

            $existingWg = $client->query(
                (new Query('/interface/wireguard/print'))->where('name', $wgName)
            )->read();

            if (is_array($existingWg) && isset($existingWg['after']['message'])) {
                throw new RuntimeException($existingWg['after']['message']);
            }

            if (is_array($existingWg) && count($existingWg) > 0 && ! empty($existingWg[0]['.id'])) {
                $client->query(
                    (new Query('/interface/wireguard/set'))
                        ->equal('.id', $existingWg[0]['.id'])
                        ->equal('listen-port', (string) $wgPort)
                        ->equal('disabled', 'no')
                )->read();
                $chrWgPubKey = trim((string) ($existingWg[0]['public-key'] ?? $chrWgPubKey));
            } else {
                $addWg = $client->query(
                    (new Query('/interface/wireguard/add'))
                        ->equal('name', $wgName)
                        ->equal('listen-port', (string) $wgPort)
                        ->equal('comment', 'RadiusOps VPN Hub')
                )->read();
                if (is_array($addWg) && isset($addWg['after']['message'])) {
                    throw new RuntimeException($addWg['after']['message']);
                }
                $freshWg = $client->query(
                    (new Query('/interface/wireguard/print'))->where('name', $wgName)
                )->read();
                if (is_array($freshWg) && ! empty($freshWg[0]['public-key'])) {
                    $chrWgPubKey = trim((string) $freshWg[0]['public-key']);
                }
            }

            // Ensure IP address on WireGuard interface
            $hubCidr = "{$hub->hub_vpn_ip}/{$prefix}";
            $existingAddr = $client->query(
                (new Query('/ip/address/print'))->where('interface', $wgName)
            )->read();
            $hasAddr = false;
            if (is_array($existingAddr)) {
                foreach ($existingAddr as $addr) {
                    if (is_array($addr) && trim((string) ($addr['address'] ?? '')) === $hubCidr) {
                        $hasAddr = true;
                        break;
                    }
                }
            }
            if (! $hasAddr) {
                $client->query(
                    (new Query('/ip/address/add'))
                        ->equal('address', $hubCidr)
                        ->equal('interface', $wgName)
                        ->equal('comment', 'RadiusOps VPN Hub Gateway')
                )->read();
            }

            // Ensure VM Server WireGuard peer exists on CHR
            if (! empty($hub->server_wg_public_key)) {
                $this->upsertChrWireGuardPeer(
                    client: $client,
                    wgInterface: $wgName,
                    publicKey: (string) $hub->server_wg_public_key,
                    allowedAddress: "{$hub->server_vpn_ip}/32",
                    comment: 'RadiusOps-VM-Server',
                );
            }

            // Ensure UDP firewall rule allows WireGuard port
            $fwRules = $client->query(
                (new Query('/ip/firewall/filter/print'))->where('comment', 'RadiusOps-VPN-WG')
            )->read();
            if (! is_array($fwRules) || count($fwRules) === 0 || empty($fwRules[0]['.id'])) {
                $addFw = (new Query('/ip/firewall/filter/add'))
                    ->equal('chain', 'input')
                    ->equal('protocol', 'udp')
                    ->equal('dst-port', (string) $wgPort)
                    ->equal('action', 'accept')
                    ->equal('comment', 'RadiusOps-VPN-WG');
                $allFw = $client->query(new Query('/ip/firewall/filter/print'))->read();
                if (is_array($allFw) && ! empty($allFw[0]['.id'])) {
                    $addFw->equal('place-before', $allFw[0]['.id']);
                }
                $client->query($addFw)->read();
            }

            $wgAvailable = true;
            $notes[] = "WireGuard '{$wgName}' (UDP {$wgPort}, Gateway {$hubCidr}) aktif di CHR";
        } catch (Throwable $e) {
            if ($hub->vm_protocol === 'wireguard') {
                $warnings[] = 'WireGuard di CHR tidak tersedia / gagal (pastikan CHR RouterOS v7): '.$e->getMessage();
            }
        }

        // 2. Setup dedicated PPP Profile + enable L2TP/SSTP Server WITHOUT overwriting CHR's existing default-profile
        try {
            $pppProfile = trim($hub->ppp_profile ?: 'vpn-radiusops');
            $existingProf = $client->query(
                (new Query('/ppp/profile/print'))->where('name', $pppProfile)
            )->read();

            if (is_array($existingProf) && count($existingProf) > 0 && ! empty($existingProf[0]['.id'])) {
                $client->query(
                    (new Query('/ppp/profile/set'))
                        ->equal('.id', $existingProf[0]['.id'])
                        ->equal('local-address', $hub->hub_vpn_ip)
                )->read();
            } else {
                $client->query(
                    (new Query('/ppp/profile/add'))
                        ->equal('name', $pppProfile)
                        ->equal('local-address', $hub->hub_vpn_ip)
                        ->equal('only-one', 'yes')
                )->read();
            }
            $notes[] = "PPP Profile khusus '{$pppProfile}' siap di CHR (profile VPN lain tidak diubah)";

            // Enable L2TP server without changing existing default-profile on CHR
            try {
                $l2tpQuery = (new Query('/interface/l2tp-server/server/set'))
                    ->equal('enabled', 'yes');
                $ipsec = trim((string) ($hub->l2tp_ipsec_secret ?? ''));
                if ($ipsec !== '') {
                    $l2tpQuery->equal('use-ipsec', 'yes')->equal('ipsec-secret', $ipsec);
                }
                $client->query($l2tpQuery)->read();
                $notes[] = 'L2TP Server aktif di CHR';
            } catch (Throwable $e) {
                $warnings[] = 'L2TP Server di CHR gagal diaktifkan: '.$e->getMessage();
            }

            // Enable SSTP server without changing existing default-profile on CHR
            try {
                $client->query(
                    (new Query('/interface/sstp-server/server/set'))
                        ->equal('enabled', 'yes')
                )->read();
                $notes[] = 'SSTP Server aktif di CHR';
            } catch (Throwable) {
                // Non-fatal if SSTP cert not yet configured on CHR
            }

            // Create VM Server PPP secret using dedicated profile when VM connects via SSTP or L2TP
            if (in_array($hub->vm_protocol, ['sstp', 'l2tp'], true) && ! empty($hub->server_ppp_username)) {
                $this->upsertChrPppSecret(
                    client: $client,
                    username: (string) $hub->server_ppp_username,
                    password: (string) $hub->server_ppp_password,
                    service: $hub->vm_protocol,
                    profile: $pppProfile,
                    localAddress: $hub->hub_vpn_ip,
                    remoteAddress: $hub->server_vpn_ip,
                    comment: 'RadiusOps-VM-Server',
                );
                $notes[] = "PPP Secret VM ({$hub->server_ppp_username} → {$hub->server_vpn_ip}) siap di CHR";
            }
        } catch (Throwable $e) {
            $warnings[] = 'Konfigurasi PPP/L2TP/SSTP di CHR gagal: '.$e->getMessage();
        }

        // 3. Ensure SRCNAT Masquerade rule for VPN subnet so DST-NAT API traffic routes back cleanly through CHR
        try {
            $this->ensureChrVpnSrcNat($client, $hub->subnet);
            $notes[] = "SRCNAT Masquerade untuk {$hub->subnet} siap di CHR";
        } catch (Throwable $e) {
            $warnings[] = 'SRCNAT VPN di CHR gagal: '.$e->getMessage();
        }

        $hub->update([
            'chr_wg_public_key' => $chrWgPubKey ?: $hub->chr_wg_public_key,
            'chr_synced_at' => now(),
            'last_error' => ! empty($warnings) ? implode('; ', $warnings) : null,
        ]);

        // Re-sync existing active peers if any
        foreach ($hub->peers()->where('is_active', true)->get() as $peer) {
            try {
                $this->syncPeerToChr($hub->fresh(), $peer);
            } catch (Throwable) {
                // Non-fatal during hub init
            }
        }

        return [
            'ok' => $wgAvailable || ! empty($notes),
            'notes' => $notes,
            'warnings' => $warnings,
            'chr_wg_public_key' => $chrWgPubKey,
        ];
    }

    /**
     * Push a single branch router peer (WireGuard or L2TP/SSTP) to the CHR Hub via RouterOS API.
     */
    public function syncPeerToChr(VpnHub $hub, VpnPeer $peer, ?string $previousPppUsername = null): void
    {
        $client = $this->chrMikrotikService($hub)->client();
        $comment = 'RadiusOps-Peer-'.Str::slug($peer->name, '-').'-#'.$peer->id;

        if ($peer->protocol === 'wireguard') {
            if (empty($peer->wg_public_key)) {
                throw new RuntimeException('Public key WireGuard peer kosong.');
            }
            $this->upsertChrWireGuardPeer(
                client: $client,
                wgInterface: trim($hub->wg_interface ?: 'wg-radiusops'),
                publicKey: (string) $peer->wg_public_key,
                allowedAddress: "{$peer->vpn_ip}/32",
                comment: $comment,
            );
        } else {
            if ($previousPppUsername !== null && $previousPppUsername !== '' && $previousPppUsername !== $peer->ppp_username) {
                try {
                    $oldSecrets = $client->query(
                        (new Query('/ppp/secret/print'))->where('name', $previousPppUsername)
                    )->read();
                    if (is_array($oldSecrets)) {
                        foreach ($oldSecrets as $row) {
                            if (is_array($row) && ! empty($row['.id'])) {
                                $client->query((new Query('/ppp/secret/remove'))->equal('.id', $row['.id']))->read();
                            }
                        }
                    }
                } catch (Throwable) {
                }
            }

            $this->upsertChrPppSecret(
                client: $client,
                username: (string) $peer->ppp_username,
                password: (string) $peer->ppp_password,
                service: in_array($peer->protocol, ['l2tp', 'sstp'], true) ? $peer->protocol : 'any',
                profile: trim($hub->ppp_profile ?: 'vpn-radiusops'),
                localAddress: $hub->hub_vpn_ip,
                remoteAddress: $peer->vpn_ip,
                comment: $comment,
            );
        }

        // Auto-create/update DST-NAT rule on CHR for forwarding RouterOS API to this branch peer
        if ($peer->nat_api_enabled && (int) ($peer->nat_api_port ?: 0) > 0) {
            $this->upsertChrDstNatApi(
                client: $client,
                dstPort: (int) $peer->nat_api_port,
                toAddress: $peer->vpn_ip,
                toPort: (int) ($peer->api_port ?: 8728),
                comment: 'RadiusOps-NAT-API-'.Str::slug($peer->name, '-').'-#'.$peer->id,
            );
        } else {
            $this->removeChrDstNatApi($client, $peer);
        }

        $peer->update(['synced_to_chr' => true]);
    }

    /**
     * Remove a branch peer (and its DST-NAT API rule) from CHR when deleted from panel.
     */
    public function removePeerFromChr(VpnHub $hub, VpnPeer $peer): void
    {
        $client = $this->chrMikrotikService($hub)->client();

        if ($peer->protocol === 'wireguard') {
            $peers = $client->query(new Query('/interface/wireguard/peers/print'))->read();
            if (is_array($peers)) {
                foreach ($peers as $row) {
                    if (! is_array($row) || empty($row['.id'])) {
                        continue;
                    }
                    $sameKey = ! empty($peer->wg_public_key) && trim((string) ($row['public-key'] ?? '')) === trim((string) $peer->wg_public_key);
                    $sameAllowed = trim((string) ($row['allowed-address'] ?? '')) === "{$peer->vpn_ip}/32";
                    if ($sameKey || $sameAllowed) {
                        $client->query((new Query('/interface/wireguard/peers/remove'))->equal('.id', $row['.id']))->read();
                    }
                }
            }
        } else {
            $secrets = $client->query(
                (new Query('/ppp/secret/print'))->where('name', (string) $peer->ppp_username)
            )->read();
            if (is_array($secrets)) {
                foreach ($secrets as $row) {
                    if (is_array($row) && ! empty($row['.id'])) {
                        $client->query((new Query('/ppp/secret/remove'))->equal('.id', $row['.id']))->read();
                    }
                }
            }
        }

        // Remove DST-NAT API rule & any custom port forwards on CHR for this branch peer
        $this->removeChrDstNatApi($client, $peer);
        foreach ($peer->portForwards()->get() as $pf) {
            try {
                $this->removeChrPortForwardRule($client, $pf);
            } catch (Throwable) {
            }
        }
    }

    /**
     * Enable or disable a VPN peer directly on CHR (without deleting it).
     */
    public function togglePeerOnChr(VpnHub $hub, VpnPeer $peer, bool $active): void
    {
        $client = $this->chrMikrotikService($hub)->client();
        $disabledVal = $active ? 'no' : 'yes';

        if ($peer->protocol === 'wireguard') {
            $peers = $client->query(new Query('/interface/wireguard/peers/print'))->read();
            if (is_array($peers)) {
                foreach ($peers as $row) {
                    if (! is_array($row) || empty($row['.id'])) {
                        continue;
                    }
                    $sameKey = ! empty($peer->wg_public_key) && trim((string) ($row['public-key'] ?? '')) === trim((string) $peer->wg_public_key);
                    $sameAllowed = trim((string) ($row['allowed-address'] ?? '')) === "{$peer->vpn_ip}/32";
                    if ($sameKey || $sameAllowed) {
                        $client->query(
                            (new Query('/interface/wireguard/peers/set'))
                                ->equal('.id', $row['.id'])
                                ->equal('disabled', $disabledVal)
                        )->read();
                    }
                }
            }
        } else {
            $secrets = $client->query(
                (new Query('/ppp/secret/print'))->where('name', (string) $peer->ppp_username)
            )->read();
            if (is_array($secrets)) {
                foreach ($secrets as $row) {
                    if (is_array($row) && ! empty($row['.id'])) {
                        $client->query(
                            (new Query('/ppp/secret/set'))
                                ->equal('.id', $row['.id'])
                                ->equal('disabled', $disabledVal)
                        )->read();
                    }
                }
            }
        }

        $peer->update(['is_active' => $active]);
    }

    /**
     * Create or update a DST-NAT port forwarding rule on CHR (Winbox, WebFig, API, SSH, Custom).
     */
    public function syncPortForwardToChr(VpnHub $hub, VpnPortForward $pf): void
    {
        $client = $this->chrMikrotikService($hub)->client();
        $comment = $this->portForwardComment($pf);

        $allNat = $client->query(new Query('/ip/firewall/nat/print'))->read();
        $matchId = null;
        if (is_array($allNat)) {
            foreach ($allNat as $row) {
                if (! is_array($row) || empty($row['.id']) || ($row['chain'] ?? '') !== 'dstnat') {
                    continue;
                }
                $rowComment = trim((string) ($row['comment'] ?? ''));
                if ($rowComment === $comment || str_starts_with($rowComment, "RadiusOps-PF-#{$pf->id}-")) {
                    $matchId = $row['.id'];
                    break;
                }
            }
        }

        if ($matchId !== null) {
            $res = $client->query(
                (new Query('/ip/firewall/nat/set'))
                    ->equal('.id', $matchId)
                    ->equal('protocol', $pf->protocol ?: 'tcp')
                    ->equal('dst-port', (string) $pf->public_port)
                    ->equal('action', 'dst-nat')
                    ->equal('to-addresses', trim($pf->target_ip))
                    ->equal('to-ports', (string) $pf->target_port)
                    ->equal('comment', $comment)
                    ->equal('disabled', $pf->is_active ? 'no' : 'yes')
            )->read();
        } else {
            $res = $client->query(
                (new Query('/ip/firewall/nat/add'))
                    ->equal('chain', 'dstnat')
                    ->equal('protocol', $pf->protocol ?: 'tcp')
                    ->equal('dst-port', (string) $pf->public_port)
                    ->equal('action', 'dst-nat')
                    ->equal('to-addresses', trim($pf->target_ip))
                    ->equal('to-ports', (string) $pf->target_port)
                    ->equal('comment', $comment)
                    ->equal('disabled', $pf->is_active ? 'no' : 'yes')
            )->read();
        }

        if (is_array($res) && isset($res['after']['message'])) {
            throw new RuntimeException('CHR DST-NAT error: '.$res['after']['message']);
        }

        $pf->update(['synced_to_chr' => true]);
    }

    /**
     * Remove a DST-NAT port forward rule from CHR.
     */
    public function removePortForwardFromChr(VpnHub $hub, VpnPortForward $pf): void
    {
        $client = $this->chrMikrotikService($hub)->client();
        $this->removeChrPortForwardRule($client, $pf);
    }

    /**
     * Clean up VPN client interface, IP address, peers, and static route on the branch MikroTik
     * using a 2-second self-cleaning RouterOS scheduler so deleting the route/peer never cuts off
     * the API connection mid-cleanup (works reliably on both RouterOS v6 & v7).
     *
     * @return array{cleaned: bool, removed_routes: int, removed_vpn: int, error: ?string}
     */
    public function cleanupBranchClientVpn(VpnHub $hub, VpnPeer $peer): array
    {
        $username = trim((string) ($peer->api_username ?: ''));
        $password = (string) ($peer->api_password ?? '');

        if ($username === '' && $password === '') {
            return [
                'cleaned' => false,
                'removed_routes' => 0,
                'removed_vpn' => 0,
                'error' => 'Kredensial API router cabang tidak tersimpan di peer VPN',
            ];
        }

        // Try direct VPN IP first, then fallback to CHR DST-NAT public host:port
        $endpoints = [
            ['host' => $peer->vpn_ip, 'port' => (int) ($peer->api_port ?: 8728)],
        ];
        if ($peer->nat_api_enabled && (int) ($peer->nat_api_port ?: 0) > 0 && ! empty($hub->public_host)) {
            $endpoints[] = ['host' => $hub->public_host, 'port' => (int) $peer->nat_api_port];
        }

        $client = null;
        $lastErr = null;
        foreach ($endpoints as $ep) {
            try {
                $mt = new MikrotikService(
                    host: $ep['host'],
                    username: $username ?: 'admin',
                    password: $password,
                    port: $ep['port'],
                    timeout: 4,
                    ssl: $ep['port'] === 8729,
                );
                $client = $mt->client();
                break;
            } catch (Throwable $e) {
                $lastErr = $e->getMessage();
            }
        }

        if (! $client) {
            return [
                'cleaned' => false,
                'removed_routes' => 0,
                'removed_vpn' => 0,
                'error' => $lastErr ?: 'Router cabang tidak dapat dihubungi via API',
            ];
        }

        $wgIf = addcslashes(trim($hub->wg_interface ?: 'wg-radiusops'), '"\\$');
        $subnet = addcslashes(trim($hub->subnet ?: '10.99.0.0/24'), '"\\$');
        $schedName = 'radiusops-vpn-cleanup';

        // Build local MikroTik cleanup commands executed atomically by RouterOS 2 seconds after API returns
        $cmds = [
            ':do { /ip route remove [find comment="RadiusOps-VPN-Route"] } on-error={};',
        ];

        if ($peer->protocol === 'wireguard') {
            $cmds[] = ":do { /ip route remove [find dst-address=\"{$subnet}\" gateway=\"{$wgIf}\"] } on-error={};";
            $cmds[] = ":do { /interface wireguard peers remove [find interface=\"{$wgIf}\"] } on-error={};";
            $cmds[] = ':do { /interface wireguard peers remove [find comment="RadiusOps CHR Hub"] } on-error={};';
            $cmds[] = ":do { /ip address remove [find interface=\"{$wgIf}\"] } on-error={};";
            $cmds[] = ':do { /ip address remove [find comment="RadiusOps VPN IP"] } on-error={};';
            $cmds[] = ":do { /interface wireguard remove [find name=\"{$wgIf}\"] } on-error={};";
            $cmds[] = ':do { /interface wireguard remove [find comment="RadiusOps VPN"] } on-error={};';
        } elseif ($peer->protocol === 'l2tp') {
            $cmds[] = ":do { /ip route remove [find dst-address=\"{$subnet}\" gateway=\"l2tp-radiusops\"] } on-error={};";
            $cmds[] = ':do { /interface l2tp-client remove [find name="l2tp-radiusops"] } on-error={};';
            $cmds[] = ':do { /interface l2tp-client remove [find comment="RadiusOps VPN"] } on-error={};';
        } else {
            $cmds[] = ":do { /ip route remove [find dst-address=\"{$subnet}\" gateway=\"sstp-radiusops\"] } on-error={};";
            $cmds[] = ':do { /interface sstp-client remove [find name="sstp-radiusops"] } on-error={};';
            $cmds[] = ':do { /interface sstp-client remove [find comment="RadiusOps VPN"] } on-error={};';
        }

        // Self-delete the one-shot scheduler immediately after cleanup completes
        $cmds[] = ":do { /system scheduler remove [find name=\"{$schedName}\"] } on-error={};";
        $onEvent = implode(' ', $cmds);

        try {
            // Remove any leftover scheduler with same name
            $existing = $client->query(
                (new Query('/system/scheduler/print'))->where('name', $schedName)
            )->read();
            if (is_array($existing)) {
                foreach ($existing as $row) {
                    if (is_array($row) && ! empty($row['.id'])) {
                        $client->query((new Query('/system/scheduler/remove'))->equal('.id', $row['.id']))->read();
                    }
                }
            }

            // Schedule cleanup to fire in 2 seconds locally on MikroTik (API call succeeds cleanly before tunnel drops)
            $addRes = $client->query(
                (new Query('/system/scheduler/add'))
                    ->equal('name', $schedName)
                    ->equal('interval', '00:00:02')
                    ->equal('on-event', $onEvent)
                    ->equal('comment', 'RadiusOps Auto VPN Cleanup')
            )->read();

            if (is_array($addRes) && isset($addRes['after']['message'])) {
                throw new RuntimeException($addRes['after']['message']);
            }
        } catch (Throwable $e) {
            return [
                'cleaned' => false,
                'removed_routes' => 0,
                'removed_vpn' => 0,
                'error' => 'Gagal menjadwalkan pembersihan VPN di MikroTik cabang: '.$e->getMessage(),
            ];
        }

        return [
            'cleaned' => true,
            'removed_routes' => 1,
            'removed_vpn' => 1,
            'error' => null,
        ];
    }

    /**
     * Automatically register/update the branch router inside `routers` and FreeRADIUS `nas` table
     * using its static VPN IP, and push any missing system-managed profiles (rad-hs-* / rad-pppoe-*) via API.
     *
     * @return array{router: Router, profiles_created: int, profiles_existing: int, profiles_error: ?string}
     */
    public function registerPeerAsRouterAndNas(VpnHub $hub, VpnPeer $peer): array
    {
        $router = $peer->router;

        $payload = [
            'name' => $peer->name,
            'host' => $peer->vpn_ip,
            'port' => (int) ($peer->api_port ?: 8728),
            'username' => trim((string) ($peer->api_username ?: 'admin')),
            'timeout' => 5,
            'use_ssl' => (int) ($peer->api_port ?: 8728) === 8729,
            'radius_secret' => (string) ($peer->radius_secret ?: 'radiusops-vpn'),
            'coa_port' => (int) ($peer->coa_port ?: 3799),
            'service_type' => $peer->service_type ?: 'both',
            'description' => trim("Via VPN Hub {$hub->name} ({$peer->protocol}) ".($peer->notes ?? '')),
            'is_active' => (bool) $peer->is_active,
            'configure_mikrotik_radius' => true,
            'radius_server_ip' => $hub->server_vpn_ip,
        ];

        if (! empty($peer->api_password)) {
            $payload['password'] = (string) $peer->api_password;
        } elseif (! $router) {
            $payload['password'] = '';
        }

        if ($router) {
            $oldHost = $router->host;
            $router->update($payload);
            if ($oldHost !== $peer->vpn_ip) {
                try {
                    Nas::query()->where('nasname', $oldHost)->delete();
                } catch (Throwable) {
                }
            }
        } else {
            $router = Router::updateOrCreate(['host' => $peer->vpn_ip], $payload);
            $peer->update(['router_id' => $router->id]);
        }

        try {
            $shortname = substr(preg_replace('/[^A-Za-z0-9_-]/', '-', $peer->name) ?: $peer->vpn_ip, 0, 32);
            Nas::updateOrCreate(
                ['nasname' => $peer->vpn_ip],
                [
                    'shortname' => $shortname,
                    'type' => 'other',
                    'ports' => (int) ($peer->coa_port ?: 3799),
                    'secret' => (string) ($peer->radius_secret ?: 'radiusops-vpn'),
                    'description' => "VPN Branch {$peer->name}",
                ]
            );
            $this->reloadFreeRadius();
        } catch (Throwable) {
            // Non-fatal if RADIUS DB offline
        }

        Cache::forget('radiusops:nas:index_payload');
        Cache::forget('radiusops:dashboard:summary');
        AppSetting::setValue('radius_server_ip', $hub->server_vpn_ip);

        // Push existing system-managed profiles (rad-hs-* / rad-pppoe-*) to this branch router via API (same as /radius/nas)
        $this->profileSync->forgetCatalogCache();
        $router = $router->fresh();
        $syncRes = ['created' => 0, 'existing' => 0, 'error' => null];
        if ($router && $router->is_active && ! app()->runningUnitTests()) {
            $syncRes = $this->profileSync->syncSystemProfilesToRouter($router);
            if ($syncRes['error'] === null) {
                $peer->update(['profiles_synced_at' => now()]);
            }
        }

        return [
            'router' => $router,
            'profiles_created' => (int) ($syncRes['created'] ?? 0),
            'profiles_existing' => (int) ($syncRes['existing'] ?? 0),
            'profiles_error' => $syncRes['error'] ?? null,
        ];
    }

    /**
     * Automatically push all panel system-managed profiles to a RADIUS branch peer
     * once its VPN tunnel becomes reachable via RouterOS API.
     *
     * @return array{ok: bool, synced: bool, created: int, existing: int, checked: int, error: ?string}
     */
    public function tryAutoSyncPeerProfiles(VpnPeer $peer): array
    {
        if (($peer->purpose ?: 'radius') === 'remote') {
            return ['ok' => true, 'synced' => true, 'created' => 0, 'existing' => 0, 'checked' => 0, 'error' => null];
        }

        $router = $peer->router ?: Router::query()->where('host', $peer->vpn_ip)->first();
        if (! $router || ! $router->is_active) {
            return [
                'ok' => false,
                'synced' => false,
                'created' => 0,
                'existing' => 0,
                'checked' => 0,
                'error' => 'Router belum terdaftar atau nonaktif di Router & NAS.',
            ];
        }

        if ($peer->router_id !== $router->id) {
            $peer->update(['router_id' => $router->id]);
        }

        $this->profileSync->forgetCatalogCache();
        $res = $this->profileSync->syncSystemProfilesToRouter($router);

        if ($res['error'] === null) {
            $peer->update(['profiles_synced_at' => now()]);

            return [
                'ok' => true,
                'synced' => true,
                'created' => (int) $res['created'],
                'existing' => (int) $res['existing'],
                'checked' => (int) $res['checked'],
                'error' => null,
            ];
        }

        return [
            'ok' => false,
            'synced' => false,
            'created' => 0,
            'existing' => 0,
            'checked' => (int) $res['checked'],
            'error' => (string) $res['error'],
        ];
    }

    /**
     * Background sweep for all RADIUS branch peers whose VPN tunnel was added before connecting,
     * automatically pushing panel profiles as soon as each branch MikroTik comes online over VPN.
     *
     * @return array{pending: int, synced: int, created: int}
     */
    public function syncAllPendingBranchProfiles(): array
    {
        $pendingPeers = VpnPeer::query()
            ->with('router')
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('purpose')->orWhere('purpose', 'radius');
            })
            ->whereNull('profiles_synced_at')
            ->orderBy('id')
            ->get();

        $synced = 0;
        $created = 0;

        foreach ($pendingPeers as $peer) {
            $res = $this->tryAutoSyncPeerProfiles($peer);
            if ($res['synced']) {
                $synced++;
                $created += $res['created'];
            }
        }

        return [
            'pending' => $pendingPeers->count(),
            'synced' => $synced,
            'created' => $created,
        ];
    }

    /**
     * Generate a clean, copy-pasteable RouterOS terminal script for a branch MikroTik router.
     */
    public function generateBranchScript(VpnHub $hub, VpnPeer $peer): string
    {
        $prefix = $hub->cidrPrefix();
        $serviceValue = match ($peer->service_type) {
            'hotspot' => 'hotspot',
            'pppoe' => 'ppp',
            default => 'hotspot,ppp',
        };
        $secret = addcslashes((string) $peer->radius_secret, '"\\$');
        $coaPort = (int) ($peer->coa_port ?: 3799);
        $serverIp = $hub->server_vpn_ip;
        $peerIp = $peer->vpn_ip;
        $pubHost = $hub->public_host;
        $subnet = $hub->subnet;

        $lines = [
            "# ======================================================================",
            "# RadiusOps VPN Client + FreeRADIUS Auto-Setup",
            "# Router Cabang : {$peer->name} ({$peerIp})",
            "# Protokol      : ".strtoupper($peer->protocol),
            "# VPN Hub CHR   : {$pubHost}  |  RADIUS Server VPN IP: {$serverIp}",
            "# ======================================================================",
            '',
        ];

        if ($peer->protocol === 'wireguard') {
            $wgIf = trim($hub->wg_interface ?: 'wg-radiusops');
            $wgPort = (int) ($hub->wg_port ?: 51820);
            $privKey = (string) ($peer->wg_private_key ?? '<PRIVATE_KEY>');
            $chrPubKey = (string) ($hub->chr_wg_public_key ?: '<PUBLIC_KEY_CHR_JALANKAN_SETUP_HUB_DULU>');

            $lines = array_merge($lines, [
                '# 1. Setup WireGuard Client ke CHR (khusus RouterOS v7)',
                "/interface wireguard remove [find name=\"{$wgIf}\"]",
                "/interface wireguard add name=\"{$wgIf}\" private-key=\"{$privKey}\" comment=\"RadiusOps VPN\"",
                "/ip address remove [find interface=\"{$wgIf}\"]",
                "/ip address add address={$peerIp}/{$prefix} interface=\"{$wgIf}\" comment=\"RadiusOps VPN IP\"",
                "/interface wireguard peers add interface=\"{$wgIf}\" public-key=\"{$chrPubKey}\" endpoint-address={$pubHost} endpoint-port={$wgPort} allowed-address={$subnet} persistent-keepalive=25s comment=\"RadiusOps CHR Hub\"",
                '',
            ]);
        } elseif ($peer->protocol === 'l2tp') {
            $ifName = 'l2tp-radiusops';
            $u = addcslashes((string) $peer->ppp_username, '"\\$');
            $p = addcslashes((string) $peer->ppp_password, '"\\$');
            $ipsec = trim((string) ($hub->l2tp_ipsec_secret ?? ''));
            $ipsecPart = $ipsec !== ''
                ? ' use-ipsec=yes ipsec-secret="'.addcslashes($ipsec, '"\\$').'"'
                : ' use-ipsec=no';

            $lines = array_merge($lines, [
                '# 1. Setup L2TP Client ke CHR (RouterOS v6 & v7)',
                "/interface l2tp-client remove [find name=\"{$ifName}\"]",
                "/interface l2tp-client add name=\"{$ifName}\" connect-to={$pubHost} user=\"{$u}\" password=\"{$p}\"{$ipsecPart} add-default-route=no disabled=no comment=\"RadiusOps VPN\"",
                "/ip route remove [find comment=\"RadiusOps-VPN-Route\"]",
                "/ip route add dst-address={$subnet} gateway=\"{$ifName}\" comment=\"RadiusOps-VPN-Route\"",
                '',
            ]);
        } else {
            $ifName = 'sstp-radiusops';
            $u = addcslashes((string) $peer->ppp_username, '"\\$');
            $p = addcslashes((string) $peer->ppp_password, '"\\$');

            $lines = array_merge($lines, [
                '# 1. Setup SSTP Client ke CHR (RouterOS v6 & v7)',
                "/interface sstp-client remove [find name=\"{$ifName}\"]",
                "/interface sstp-client add name=\"{$ifName}\" connect-to={$pubHost} user=\"{$u}\" password=\"{$p}\" verify-server-certificate=no add-default-route=no disabled=no comment=\"RadiusOps VPN\"",
                "/ip route remove [find comment=\"RadiusOps-VPN-Route\"]",
                "/ip route add dst-address={$subnet} gateway=\"{$ifName}\" comment=\"RadiusOps-VPN-Route\"",
                '',
            ]);
        }

        // Standalone VPN Remote account (outside RADIUS): VPN client + remote port info only, no /radius config!
        if (($peer->purpose ?: 'radius') === 'remote') {
            $forwards = $peer->portForwards()->where('is_active', true)->get();
            if ($forwards->isNotEmpty()) {
                $lines[] = '# Remote Access Endpoints (via DST-NAT CHR):';
                foreach ($forwards as $pf) {
                    $lines[] = "#   - {$pf->label} ({$pf->protocol}) : {$pubHost}:{$pf->public_port} -> {$pf->target_ip}:{$pf->target_port}";
                }
            }

            return implode("\n", $lines);
        }

        // Common RADIUS section with src-address set to static VPN IP.
        // Only pass place-before when existing /radius entries exist (otherwise RouterOS fails with "no such item").
        $radBase = "/radius add service={$serviceValue} address={$serverIp} src-address={$peerIp} secret=\"{$secret}\" authentication-port=1812 accounting-port=1813 timeout=3000ms comment=\"RadiusOps Auto-Config\"";
        $lines = array_merge($lines, [
            '# 2. Konfigurasi FreeRADIUS lewat Tunnel VPN (otomatis paling atas jika sudah ada RADIUS lain)',
            "/radius remove [find comment=\"RadiusOps Auto-Config\"]",
            "/radius remove [find address={$serverIp}]",
            ":if ([:len [/radius find]] > 0) do={ {$radBase} place-before=([/radius find]->0) } else={ {$radBase} }",
            "/radius incoming set accept=yes port={$coaPort}",
            '',
            '# 3. Aktifkan use-radius sesuai layanan router ini',
        ]);

        if (in_array($peer->service_type, ['hotspot', 'both'], true)) {
            $lines[] = '/ip hotspot profile set [find name!="default"] use-radius=yes radius-accounting=yes radius-interim-update=00:01:00';
            $lines[] = '/ip hotspot set [find keepalive-timeout=none] keepalive-timeout=00:01:00';
        } else {
            $lines[] = '/ip hotspot profile set [find name!="default"] use-radius=no';
        }

        if (in_array($peer->service_type, ['pppoe', 'both'], true)) {
            $lines[] = '/ppp aaa set use-radius=yes accounting=yes';
        } else {
            $lines[] = '/ppp aaa set use-radius=no';
        }

        return implode("\n", $lines);
    }

    /**
     * Connect this RadiusOps Ubuntu/Debian VM to the CHR VPN Hub via vpn-tunnel.sh.
     *
     * @return array<string, mixed>
     */
    public function connectVmToHub(VpnHub $hub): array
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return [
                'ok' => false,
                'message' => 'Auto-connect VPN di VM hanya tersedia di server Linux (Ubuntu/Debian).',
            ];
        }

        if ($hub->vm_protocol === 'wireguard' && (empty($hub->chr_wg_public_key) || empty($hub->server_wg_private_key))) {
            return [
                'ok' => false,
                'message' => 'Public key WireGuard CHR belum tersedia. Klik "Sync ke CHR" terlebih dahulu.',
            ];
        }

        if (! $this->canManageVmVpn()) {
            return [
                'ok' => false,
                'message' => 'Izin sudoers VPN belum aktif di VM ini. Jalankan perintah aktivasi sudoers sekali di SSH, lalu klik Hubungkan VPN VM.',
            ];
        }

        $tmpFile = storage_path('app/vpn-apply-'.Str::random(12).'.json');
        @mkdir(dirname($tmpFile), 0775, true);

        $cfg = [
            'vm_protocol' => $hub->vm_protocol,
            'public_host' => $hub->public_host,
            'subnet' => $hub->subnet,
            'hub_vpn_ip' => $hub->hub_vpn_ip,
            'server_vpn_ip' => $hub->server_vpn_ip,
            'cidr_prefix' => $hub->cidrPrefix(),
            'wg_interface' => $hub->wg_interface ?: 'wg-radiusops',
            'wg_port' => (int) ($hub->wg_port ?: 51820),
            'chr_wg_public_key' => $hub->chr_wg_public_key,
            'server_wg_private_key' => $hub->server_wg_private_key,
            'server_ppp_username' => $hub->server_ppp_username,
            'server_ppp_password' => $hub->server_ppp_password,
            'l2tp_ipsec_secret' => $hub->l2tp_ipsec_secret,
        ];

        file_put_contents($tmpFile, json_encode($cfg, JSON_UNESCAPED_SLASHES));
        @chmod($tmpFile, 0640);

        $bash = is_executable('/usr/bin/bash') ? '/usr/bin/bash' : '/bin/bash';
        $script = base_path('vpn-tunnel.sh');

        try {
            $res = Process::timeout(60)->run(['sudo', '-n', $bash, $script, 'apply', $tmpFile]);
            @unlink($tmpFile);

            $decoded = json_decode(trim($res->output()), true);
            if ($res->successful() && is_array($decoded) && ! empty($decoded['ok'])) {
                $hub->update(['vm_connected_at' => now(), 'last_error' => null]);
                $this->forgetVmStatusCache($hub);

                return $decoded;
            }

            $err = is_array($decoded) && ! empty($decoded['message'])
                ? (string) $decoded['message']
                : trim($res->errorOutput() ?: $res->output() ?: 'Gagal mengaktifkan tunnel VPN di VM.');

            return ['ok' => false, 'message' => $err];
        } catch (Throwable $e) {
            @unlink($tmpFile);

            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Disconnect VM VPN tunnel cleanly.
     *
     * @return array{ok: bool, message: string}
     */
    public function disconnectVm(?VpnHub $hub): array
    {
        if (PHP_OS_FAMILY !== 'Linux' || ! $this->canManageVmVpn()) {
            return ['ok' => false, 'message' => 'Auto-manage VPN hanya tersedia di server Linux dengan sudoers aktif.'];
        }

        $bash = is_executable('/usr/bin/bash') ? '/usr/bin/bash' : '/bin/bash';
        $script = base_path('vpn-tunnel.sh');
        $iface = $hub?->wg_interface ?: 'wg-radiusops';

        $res = Process::timeout(15)->run(['sudo', '-n', $bash, $script, 'disconnect', $iface]);
        if ($hub) {
            $hub->update(['vm_connected_at' => null]);
            $this->forgetVmStatusCache($hub);
        }

        $decoded = json_decode(trim($res->output()), true);

        return [
            'ok' => $res->successful(),
            'message' => is_array($decoded) && ! empty($decoded['message'])
                ? (string) $decoded['message']
                : 'Tunnel VPN di VM diputus.',
        ];
    }

    public function forgetVmStatusCache(?VpnHub $hub = null): void
    {
        if ($hub) {
            Cache::forget("radiusops:vpn:vm_status:{$hub->id}");
        }
    }

    /**
     * Check live tunnel status on the VM (interface IP, ping to CHR hub, handshake).
     * Cached for 15s by default so /radius/vpn loads and Inertia prefetches stay instant.
     *
     * @return array<string, mixed>
     */
    public function getVmStatus(?VpnHub $hub, bool $fresh = false): array
    {
        $default = [
            'connected' => false,
            'local_ip' => null,
            'ping_ms' => null,
            'last_handshake' => null,
            'rx_bytes' => 0,
            'tx_bytes' => 0,
        ];

        if (! $hub || PHP_OS_FAMILY !== 'Linux' || app()->runningUnitTests()) {
            return $default;
        }

        $cacheKey = "radiusops:vpn:vm_status:{$hub->id}";
        if ($fresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, 15, function () use ($hub, $default): array {
            $script = base_path('vpn-tunnel.sh');
            if (! is_file($script)) {
                return $default;
            }

            $bash = is_executable('/usr/bin/bash') ? '/usr/bin/bash' : '/bin/bash';
            $iface = $hub->wg_interface ?: 'wg-radiusops';

            try {
                $cmd = $this->canManageVmVpn()
                    ? ['sudo', '-n', $bash, $script, 'status', $iface, (string) $hub->hub_vpn_ip, (string) $hub->vm_protocol]
                    : [$bash, $script, 'status', $iface, (string) $hub->hub_vpn_ip, (string) $hub->vm_protocol];

                $res = Process::timeout(6)->run($cmd);
                $decoded = json_decode(trim($res->output()), true);
                if ($res->successful() && is_array($decoded)) {
                    return array_merge($default, $decoded);
                }
            } catch (Throwable) {
                // Non-fatal
            }

            return $default;
        });
    }

    public function canManageVmVpn(): bool
    {
        if (PHP_OS_FAMILY !== 'Linux' || app()->runningUnitTests()) {
            return false;
        }

        return (bool) Cache::remember('radiusops:vpn:can_manage_vm', 300, function (): bool {
            $script = base_path('vpn-tunnel.sh');
            if (! is_file($script)) {
                return false;
            }

            try {
                $list = Process::timeout(3)->run(['sudo', '-n', '-l']);
                if ($list->successful() && str_contains($list->output(), $script)) {
                    return true;
                }
            } catch (Throwable) {
            }

            return false;
        });
    }

    private function chrMikrotikService(VpnHub $hub): MikrotikService
    {
        return new MikrotikService(
            host: $hub->public_host,
            username: $hub->api_username,
            password: (string) $hub->api_password,
            port: (int) ($hub->api_port ?: 8728),
            timeout: 6,
            ssl: (bool) $hub->api_use_ssl || (int) $hub->api_port === 8729,
        );
    }

    private function upsertChrWireGuardPeer(
        \RouterOS\Client $client,
        string $wgInterface,
        string $publicKey,
        string $allowedAddress,
        string $comment,
    ): void {
        $existing = $client->query(
            (new Query('/interface/wireguard/peers/print'))->where('interface', $wgInterface)
        )->read();

        $matchId = null;
        if (is_array($existing)) {
            foreach ($existing as $row) {
                if (! is_array($row) || empty($row['.id'])) {
                    continue;
                }
                if (
                    trim((string) ($row['public-key'] ?? '')) === trim($publicKey)
                    || trim((string) ($row['allowed-address'] ?? '')) === trim($allowedAddress)
                    || trim((string) ($row['comment'] ?? '')) === trim($comment)
                ) {
                    $matchId = $row['.id'];
                    break;
                }
            }
        }

        if ($matchId !== null) {
            $res = $client->query(
                (new Query('/interface/wireguard/peers/set'))
                    ->equal('.id', $matchId)
                    ->equal('public-key', trim($publicKey))
                    ->equal('allowed-address', trim($allowedAddress))
                    ->equal('comment', $comment)
                    ->equal('disabled', 'no')
            )->read();
        } else {
            $res = $client->query(
                (new Query('/interface/wireguard/peers/add'))
                    ->equal('interface', $wgInterface)
                    ->equal('public-key', trim($publicKey))
                    ->equal('allowed-address', trim($allowedAddress))
                    ->equal('comment', $comment)
            )->read();
        }

        if (is_array($res) && isset($res['after']['message'])) {
            throw new RuntimeException('CHR WireGuard Peer error: '.$res['after']['message']);
        }
    }

    private function upsertChrPppSecret(
        \RouterOS\Client $client,
        string $username,
        string $password,
        string $service,
        string $profile,
        string $localAddress,
        string $remoteAddress,
        string $comment,
    ): void {
        $existing = $client->query(
            (new Query('/ppp/secret/print'))->where('name', $username)
        )->read();

        if (is_array($existing) && count($existing) > 0 && ! empty($existing[0]['.id'])) {
            $res = $client->query(
                (new Query('/ppp/secret/set'))
                    ->equal('.id', $existing[0]['.id'])
                    ->equal('password', $password)
                    ->equal('service', $service)
                    ->equal('profile', $profile)
                    ->equal('local-address', $localAddress)
                    ->equal('remote-address', $remoteAddress)
                    ->equal('comment', $comment)
                    ->equal('disabled', 'no')
            )->read();
        } else {
            $res = $client->query(
                (new Query('/ppp/secret/add'))
                    ->equal('name', $username)
                    ->equal('password', $password)
                    ->equal('service', $service)
                    ->equal('profile', $profile)
                    ->equal('local-address', $localAddress)
                    ->equal('remote-address', $remoteAddress)
                    ->equal('comment', $comment)
            )->read();
        }

        if (is_array($res) && isset($res['after']['message'])) {
            throw new RuntimeException('CHR PPP Secret error: '.$res['after']['message']);
        }
    }

    private function ensureChrVpnSrcNat(\RouterOS\Client $client, string $subnet): void
    {
        $existing = $client->query(
            (new Query('/ip/firewall/nat/print'))->where('comment', 'RadiusOps-VPN-SRCNAT')
        )->read();

        if (is_array($existing) && count($existing) > 0 && ! empty($existing[0]['.id'])) {
            $res = $client->query(
                (new Query('/ip/firewall/nat/set'))
                    ->equal('.id', $existing[0]['.id'])
                    ->equal('chain', 'srcnat')
                    ->equal('dst-address', trim($subnet))
                    ->equal('action', 'masquerade')
                    ->equal('disabled', 'no')
            )->read();
        } else {
            $res = $client->query(
                (new Query('/ip/firewall/nat/add'))
                    ->equal('chain', 'srcnat')
                    ->equal('dst-address', trim($subnet))
                    ->equal('action', 'masquerade')
                    ->equal('comment', 'RadiusOps-VPN-SRCNAT')
            )->read();
        }

        if (is_array($res) && isset($res['after']['message'])) {
            throw new RuntimeException($res['after']['message']);
        }
    }

    private function upsertChrDstNatApi(
        \RouterOS\Client $client,
        int $dstPort,
        string $toAddress,
        int $toPort,
        string $comment,
    ): void {
        $allNat = $client->query(new Query('/ip/firewall/nat/print'))->read();
        $matchId = null;

        if (is_array($allNat)) {
            foreach ($allNat as $row) {
                if (! is_array($row) || empty($row['.id'])) {
                    continue;
                }
                if (($row['chain'] ?? '') !== 'dstnat') {
                    continue;
                }
                $sameComment = trim((string) ($row['comment'] ?? '')) === $comment;
                $sameTarget = trim((string) ($row['to-addresses'] ?? '')) === trim($toAddress)
                    && (int) ($row['to-ports'] ?? 0) === $toPort
                    && str_starts_with((string) ($row['comment'] ?? ''), 'RadiusOps-NAT-API-');
                $samePort = (int) ($row['dst-port'] ?? 0) === $dstPort
                    && str_starts_with((string) ($row['comment'] ?? ''), 'RadiusOps-NAT-API-');

                if ($sameComment || $sameTarget || $samePort) {
                    $matchId = $row['.id'];
                    break;
                }
            }
        }

        if ($matchId !== null) {
            $res = $client->query(
                (new Query('/ip/firewall/nat/set'))
                    ->equal('.id', $matchId)
                    ->equal('protocol', 'tcp')
                    ->equal('dst-port', (string) $dstPort)
                    ->equal('action', 'dst-nat')
                    ->equal('to-addresses', trim($toAddress))
                    ->equal('to-ports', (string) $toPort)
                    ->equal('comment', $comment)
                    ->equal('disabled', 'no')
            )->read();
        } else {
            $res = $client->query(
                (new Query('/ip/firewall/nat/add'))
                    ->equal('chain', 'dstnat')
                    ->equal('protocol', 'tcp')
                    ->equal('dst-port', (string) $dstPort)
                    ->equal('action', 'dst-nat')
                    ->equal('to-addresses', trim($toAddress))
                    ->equal('to-ports', (string) $toPort)
                    ->equal('comment', $comment)
            )->read();
        }

        if (is_array($res) && isset($res['after']['message'])) {
            throw new RuntimeException('CHR DST-NAT API error: '.$res['after']['message']);
        }
    }

    private function removeChrDstNatApi(\RouterOS\Client $client, VpnPeer $peer): void
    {
        $expectedComment = 'RadiusOps-NAT-API-'.Str::slug($peer->name, '-').'-#'.$peer->id;
        $allNat = $client->query(new Query('/ip/firewall/nat/print'))->read();
        if (! is_array($allNat)) {
            return;
        }

        foreach ($allNat as $row) {
            if (! is_array($row) || empty($row['.id']) || ($row['chain'] ?? '') !== 'dstnat') {
                continue;
            }
            $rowComment = trim((string) ($row['comment'] ?? ''));
            $matchesComment = $rowComment === $expectedComment;
            $matchesPeerIp = trim((string) ($row['to-addresses'] ?? '')) === trim($peer->vpn_ip)
                && str_starts_with($rowComment, 'RadiusOps-NAT-API-');

            if ($matchesComment || $matchesPeerIp) {
                $client->query(
                    (new Query('/ip/firewall/nat/remove'))->equal('.id', $row['.id'])
                )->read();
            }
        }
    }

    private function portForwardComment(VpnPortForward $pf): string
    {
        $slug = Str::slug($pf->label ?: $pf->service_preset ?: 'port', '-');

        return "RadiusOps-PF-#{$pf->id}-{$slug}";
    }

    private function removeChrPortForwardRule(\RouterOS\Client $client, VpnPortForward $pf): void
    {
        $prefix = "RadiusOps-PF-#{$pf->id}-";
        $allNat = $client->query(new Query('/ip/firewall/nat/print'))->read();
        if (! is_array($allNat)) {
            return;
        }

        foreach ($allNat as $row) {
            if (! is_array($row) || empty($row['.id']) || ($row['chain'] ?? '') !== 'dstnat') {
                continue;
            }
            $rowComment = trim((string) ($row['comment'] ?? ''));
            if (str_starts_with($rowComment, $prefix)) {
                $client->query(
                    (new Query('/ip/firewall/nat/remove'))->equal('.id', $row['.id'])
                )->read();
            }
        }
    }

    private function reloadFreeRadius(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || app()->runningUnitTests() || ! config('services.freeradius.auto_reload', false)) {
            return;
        }
        $systemctl = is_executable('/usr/bin/systemctl') ? '/usr/bin/systemctl' : '/bin/systemctl';
        try {
            Process::timeout(5)->run(['sudo', '-n', $systemctl, 'restart', 'freeradius']);
        } catch (Throwable) {
        }
    }

    /**
     * Pure-PHP RFC 7748 X25519 scalar multiplication with basepoint u = 9 (fallback when libsodium is unavailable).
     */
    private function x25519Base(string $scalarBytes): string
    {
        $p = '57896044618658097711785492504343953926634992332820282019728792003956564819949'; // 2^255 - 19
        $a24 = '121665';

        $mod = static function (string $n) use ($p): string {
            $r = bcmod($n, $p);

            return str_starts_with($r, '-') ? bcadd($r, $p) : $r;
        };

        $add = static fn (string $a, string $b): string => $mod(bcadd($a, $b));
        $sub = static fn (string $a, string $b): string => $mod(bcsub($a, $b));
        $mul = static fn (string $a, string $b): string => $mod(bcmul($a, $b));

        // Decode little-endian 32-byte scalar
        $k = '0';
        for ($i = 31; $i >= 0; $i--) {
            $k = bcadd(bcmul($k, '256'), (string) ord($scalarBytes[$i]));
        }

        $x1 = '9';
        $x2 = '1';
        $z2 = '0';
        $x3 = $x1;
        $z3 = '1';
        $swap = 0;

        for ($t = 254; $t >= 0; $t--) {
            $byteIdx = intdiv($t, 8);
            $bitIdx = $t % 8;
            $kt = (ord($scalarBytes[$byteIdx]) >> $bitIdx) & 1;
            $swap ^= $kt;
            if ($swap) {
                [$x2, $x3] = [$x3, $x2];
                [$z2, $z3] = [$z3, $z2];
            }
            $swap = $kt;

            $A = $add($x2, $z2);
            $AA = $mul($A, $A);
            $B = $sub($x2, $z2);
            $BB = $mul($B, $B);
            $E = $sub($AA, $BB);
            $C = $add($x3, $z3);
            $D = $sub($x3, $z3);
            $DA = $mul($D, $A);
            $CB = $mul($C, $B);
            $x3 = $mul($add($DA, $CB), $add($DA, $CB));
            $z3 = $mul($x1, $mul($sub($DA, $CB), $sub($DA, $CB)));
            $x2 = $mul($AA, $BB);
            $z2 = $mul($E, $add($AA, $mul($a24, $E)));
        }

        if ($swap) {
            [$x2, $x3] = [$x3, $x2];
            [$z2, $z3] = [$z3, $z2];
        }

        // Modular inverse z2^(p-2) mod p via binary exponentiation
        $inv = '1';
        $base = $z2;
        $exp = bcsub($p, '2');
        while (bccomp($exp, '0') > 0) {
            if (bcmod($exp, '2') === '1') {
                $inv = $mul($inv, $base);
            }
            $base = $mul($base, $base);
            $exp = bcdiv($exp, '2', 0);
        }

        $u = $mul($x2, $inv);

        // Encode u as 32-byte little-endian
        $out = '';
        for ($i = 0; $i < 32; $i++) {
            $out .= chr((int) bcmod($u, '256'));
            $u = bcdiv($u, '256', 0);
        }

        return $out;
    }
}
