<?php

namespace App\Services;

use App\Models\Router;
use RouterOS\Client;
use RouterOS\Config;
use RouterOS\Query;
use RuntimeException;
use Throwable;

class MikrotikService
{
    private string $host;
    private int $port;
    private string $username;
    private string $password;
    private int $timeout;
    private bool $ssl;
    private int $attempts;
    private ?Client $client = null;

    public function __construct(
        string $host,
        string $username,
        string $password,
        int $port = 8728,
        int $timeout = 5,
        ?bool $ssl = null,
        int $attempts = 1,
    ) {
        $this->host = trim($host);
        $this->port = $port > 0 ? $port : 8728;
        $this->username = $username;
        $this->password = $password;
        $this->timeout = max(1, min($timeout, 30));
        $this->ssl = $ssl ?? ($this->port === Config::PORT_SSL);
        $this->attempts = max(1, $attempts);
    }

    public static function fromRouter(Router $router, ?int $maxTimeout = null): self
    {
        $timeout = (int) ($router->timeout ?: 5);
        if ($maxTimeout !== null && $maxTimeout > 0) {
            $timeout = min($maxTimeout, max(1, $timeout));
        }

        return new self(
            host: $router->host,
            username: $router->username,
            password: (string) $router->password,
            port: (int) ($router->port ?: 8728),
            timeout: $timeout,
            ssl: (bool) $router->use_ssl || ((int) $router->port === Config::PORT_SSL),
            attempts: 1,
        );
    }

    public static function fromArray(array $config): self
    {
        $port = (int) ($config['port'] ?? 8728);

        return new self(
            host: (string) ($config['host'] ?? ''),
            username: (string) ($config['username'] ?? ''),
            password: (string) ($config['password'] ?? ''),
            port: $port,
            timeout: (int) ($config['timeout'] ?? 5),
            ssl: isset($config['use_ssl']) ? (bool) $config['use_ssl'] : ($port === Config::PORT_SSL),
        );
    }

    /**
     * Build and memoize RouterOS API Client instance.
     *
     * @throws RuntimeException
     */
    public function client(): Client
    {
        if ($this->client instanceof Client) {
            return $this->client;
        }

        if ($this->host === '') {
            throw new RuntimeException('Host MikroTik belum dikonfigurasi.');
        }

        try {
            $config = new Config([
                'host' => $this->host,
                'user' => $this->username,
                'pass' => $this->password,
                'port' => $this->port,
                'timeout' => $this->timeout,
                'socket_timeout' => $this->timeout + 2,
                'ssl' => $this->ssl,
                'attempts' => $this->attempts,
                'delay' => 0,
            ]);

            $this->client = new Client($config);

            return $this->client;
        } catch (Throwable $e) {
            throw new RuntimeException(
                sprintf(
                    'Gagal terhubung ke MikroTik (%s:%d%s): %s',
                    $this->host,
                    $this->port,
                    $this->ssl ? ' SSL' : '',
                    $e->getMessage()
                ),
                (int) $e->getCode(),
                $e
            );
        }
    }

    /**
     * Test connectivity and gather RouterOS identity & resource summary.
     *
     * @return array<string, mixed>
     */
    public function testConnection(): array
    {
        $startedAt = microtime(true);

        try {
            $client = $this->client();

            $identityRows = $client->query(new Query('/system/identity/print'))->read();
            $resourceRows = $client->query(new Query('/system/resource/print'))->read();

            $identity = $identityRows[0]['name'] ?? 'MikroTik';
            $resource = $resourceRows[0] ?? [];

            return [
                'connected' => true,
                'host' => $this->host,
                'port' => $this->port,
                'ssl' => $this->ssl,
                'identity' => $identity,
                'version' => $resource['version'] ?? null,
                'board_name' => $resource['board-name'] ?? null,
                'architecture' => $resource['architecture-name'] ?? null,
                'uptime' => $resource['uptime'] ?? null,
                'cpu_load' => isset($resource['cpu-load']) ? (int) $resource['cpu-load'] : null,
                'free_memory' => isset($resource['free-memory']) ? (int) $resource['free-memory'] : null,
                'total_memory' => isset($resource['total-memory']) ? (int) $resource['total-memory'] : null,
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'error' => null,
            ];
        } catch (Throwable $e) {
            return [
                'connected' => false,
                'host' => $this->host,
                'port' => $this->port,
                'ssl' => $this->ssl,
                'identity' => null,
                'version' => null,
                'board_name' => null,
                'architecture' => null,
                'uptime' => null,
                'cpu_load' => null,
                'free_memory' => null,
                'total_memory' => null,
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Retrieve list of interfaces from RouterOS.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getInterfaces(): array
    {
        $rows = $this->client()->query(new Query('/interface/print'))->read();

        return array_values(array_map(static function (array $row): array {
            return [
                'id' => $row['.id'] ?? null,
                'name' => $row['name'] ?? '-',
                'type' => $row['type'] ?? '-',
                'mac_address' => $row['mac-address'] ?? null,
                'running' => ($row['running'] ?? 'false') === 'true',
                'disabled' => ($row['disabled'] ?? 'false') === 'true',
                'rx_byte' => isset($row['rx-byte']) ? (int) $row['rx-byte'] : 0,
                'tx_byte' => isset($row['tx-byte']) ? (int) $row['tx-byte'] : 0,
                'comment' => $row['comment'] ?? null,
            ];
        }, is_array($rows) ? $rows : []));
    }

    /**
     * Retrieve active PPP / PPPoE sessions from RouterOS.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getActivePpp(): array
    {
        $rows = $this->client()->query(new Query('/ppp/active/print'))->read();

        return array_values(array_map(static function (array $row): array {
            return [
                'mikrotik_id' => $row['.id'] ?? null,
                'service_type' => 'pppoe',
                'service' => $row['service'] ?? 'pppoe',
                'username' => $row['name'] ?? '-',
                'address' => $row['address'] ?? null,
                'caller_id' => $row['caller-id'] ?? null,
                'uptime' => $row['uptime'] ?? null,
                'session_id' => $row['session-id'] ?? null,
                'radius' => ($row['radius'] ?? 'false') === 'true',
                'limit_bytes_in' => isset($row['limit-bytes-in']) ? (int) $row['limit-bytes-in'] : null,
                'limit_bytes_out' => isset($row['limit-bytes-out']) ? (int) $row['limit-bytes-out'] : null,
            ];
        }, is_array($rows) ? $rows : []));
    }

    /**
     * Retrieve active Hotspot sessions from RouterOS.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getActiveHotspot(): array
    {
        $rows = $this->client()->query(new Query('/ip/hotspot/active/print'))->read();

        return array_values(array_map(static function (array $row): array {
            return [
                'mikrotik_id' => $row['.id'] ?? null,
                'service_type' => 'hotspot',
                'service' => $row['server'] ?? 'hotspot',
                'username' => $row['user'] ?? '-',
                'address' => $row['address'] ?? null,
                'caller_id' => $row['mac-address'] ?? null,
                'uptime' => $row['uptime'] ?? null,
                'session_id' => $row['.id'] ?? null,
                'radius' => ($row['radius'] ?? 'false') === 'true',
                'bytes_in' => isset($row['bytes-in']) ? (int) $row['bytes-in'] : 0,
                'bytes_out' => isset($row['bytes-out']) ? (int) $row['bytes-out'] : 0,
                'idle_time' => $row['idle-time'] ?? null,
            ];
        }, is_array($rows) ? $rows : []));
    }

    /**
     * Retrieve Hotspot Users from RouterOS (/ip/hotspot/user/print) for importing into RadiusOps.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getHotspotUsers(): array
    {
        $rows = $this->client()->query(new Query('/ip/hotspot/user/print'))->read();
        if (! is_array($rows)) {
            return [];
        }

        $users = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            // Skip RouterOS built-in default-trial / empty placeholder rows
            if ($name === '' || $name === 'default-trial') {
                continue;
            }

            $uptime = trim((string) ($row['uptime'] ?? '0s'));
            $bytesIn = (int) ($row['bytes-in'] ?? 0);
            $bytesOut = (int) ($row['bytes-out'] ?? 0);

            $users[] = [
                'id' => (string) ($row['.id'] ?? ''),
                'username' => $name,
                'password' => (string) ($row['password'] ?? ''),
                'profile' => trim((string) ($row['profile'] ?? 'default')) ?: 'default',
                'comment' => trim((string) ($row['comment'] ?? '')),
                'limit_uptime' => isset($row['limit-uptime']) ? trim((string) $row['limit-uptime']) : null,
                'limit_bytes_total' => isset($row['limit-bytes-total']) ? trim((string) $row['limit-bytes-total']) : null,
                'server' => trim((string) ($row['server'] ?? 'all')) ?: 'all',
                'disabled' => ($row['disabled'] ?? 'false') === 'true',
                'uptime' => $uptime,
                'bytes_in' => $bytesIn,
                'bytes_out' => $bytesOut,
                'is_used' => ($uptime !== '' && $uptime !== '0s') || ($bytesIn + $bytesOut) > 0,
            ];
        }

        return $users;
    }

    /**
     * Remove local Hotspot Users from RouterOS (/ip/hotspot/user/remove) by .id list.
     *
     * @param  array<int, string>  $ids
     */
    public function removeHotspotUsers(array $ids): int
    {
        $cleanIds = array_values(array_unique(array_filter(array_map(static fn ($v) => trim((string) $v), $ids))));
        if (empty($cleanIds)) {
            return 0;
        }

        $client = $this->client();
        $removed = 0;

        foreach ($cleanIds as $id) {
            try {
                $res = $client->query(
                    (new Query('/ip/hotspot/user/remove'))->equal('.id', $id)
                )->read();
                if (! (is_array($res) && isset($res['after']['message']))) {
                    $removed++;
                }
            } catch (Throwable) {
                // Non-fatal per user
            }
        }

        return $removed;
    }

    /**
     * Retrieve Hotspot User Profiles from RouterOS for Mikrotik-Group (Parent Queue) selection.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getHotspotUserProfiles(): array
    {
        $rows = $this->client()->query(new Query('/ip/hotspot/user/profile/print'))->read();

        return array_values(array_map(static function (array $row): array {
            return [
                'id' => $row['.id'] ?? null,
                'name' => $row['name'] ?? '-',
                'parent_queue' => $row['parent-queue'] ?? null,
                'rate_limit' => $row['rate-limit'] ?? null,
                'shared_users' => $row['shared-users'] ?? null,
                'address_pool' => $row['address-pool'] ?? null,
            ];
        }, is_array($rows) ? $rows : []));
    }

    /**
     * Retrieve PPP Profiles from RouterOS (/ppp/profile/print) for PPPoE Mikrotik-Group selection.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPppProfiles(): array
    {
        $rows = $this->client()->query(new Query('/ppp/profile/print'))->read();

        return array_values(array_map(static function (array $row): array {
            return [
                'id' => $row['.id'] ?? null,
                'name' => $row['name'] ?? '-',
                'local_address' => $row['local-address'] ?? null,
                'remote_address' => $row['remote-address'] ?? null,
                'parent_queue' => $row['parent-queue'] ?? null,
                'rate_limit' => $row['rate-limit'] ?? null,
                'only_one' => $row['only-one'] ?? null,
            ];
        }, is_array($rows) ? $rows : []));
    }

    /**
     * Retrieve IP Pools from RouterOS (/ip/pool/print) for PPPoE Remote IP Pool (Framed-Pool) selection.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getIpPools(): array
    {
        $rows = $this->client()->query(new Query('/ip/pool/print'))->read();

        return array_values(array_map(static function (array $row): array {
            return [
                'id' => $row['.id'] ?? null,
                'name' => $row['name'] ?? '-',
                'ranges' => $row['ranges'] ?? null,
            ];
        }, is_array($rows) ? $rows : []));
    }

    /**
     * Configure RADIUS client entry, CoA incoming port, and Hotspot use-radius on MikroTik.
     *
     * @return array<string, mixed>
     */
    public function configureRadius(
        string $radiusServerIp,
        string $secret,
        string $serviceType = 'both',
        int $coaPort = 3799,
        bool $enableHotspotRadius = true,
    ): array {
        $client = $this->client();
        $radiusIp = trim($radiusServerIp);

        if ($radiusIp === '') {
            throw new RuntimeException('IP Server FreeRADIUS wajib diisi untuk konfigurasi RADIUS di MikroTik.');
        }

        $serviceValue = match ($serviceType) {
            'hotspot' => 'hotspot',
            'pppoe' => 'ppp',
            default => 'hotspot,ppp',
        };

        // 1. Add or update /radius client entry matching the FreeRADIUS server IP & place at the very top
        $allRadius = $client->query(new Query('/radius/print'))->read();
        $allRadius = is_array($allRadius) ? array_values(array_filter($allRadius, fn ($r) => is_array($r) && ! empty($r['.id']))) : [];
        $firstId = $allRadius[0]['.id'] ?? null;

        $existingId = null;
        foreach ($allRadius as $entry) {
            if (trim((string) ($entry['address'] ?? '')) === $radiusIp) {
                $existingId = $entry['.id'];
                break;
            }
        }

        $action = 'added';
        $movedToTop = false;

        if ($existingId !== null) {
            $action = 'updated';
            $setRes = $client->query(
                (new Query('/radius/set'))
                    ->equal('.id', $existingId)
                    ->equal('service', $serviceValue)
                    ->equal('secret', $secret)
                    ->equal('authentication-port', '1812')
                    ->equal('accounting-port', '1813')
                    ->equal('disabled', 'no')
                    ->equal('comment', 'RadiusOps Auto-Config')
            )->read();
            $this->assertNoTrap($setRes, 'Memperbarui RADIUS client di MikroTik');

            if ($firstId !== null && $existingId !== $firstId) {
                $moveRes = $client->query(
                    (new Query('/radius/move'))
                        ->equal('numbers', $existingId)
                        ->equal('destination', $firstId)
                )->read();
                $this->assertNoTrap($moveRes, 'Memindahkan RADIUS client ke posisi paling atas');
                $movedToTop = true;
            }
        } else {
            $addQuery = (new Query('/radius/add'))
                ->equal('service', $serviceValue)
                ->equal('address', $radiusIp)
                ->equal('secret', $secret)
                ->equal('authentication-port', '1812')
                ->equal('accounting-port', '1813')
                ->equal('timeout', '3000ms')
                ->equal('comment', 'RadiusOps Auto-Config');

            if ($firstId !== null) {
                $addQuery->equal('place-before', $firstId);
                $movedToTop = true;
            }

            $addRes = $client->query($addQuery)->read();
            $this->assertNoTrap($addRes, 'Menambahkan RADIUS client di MikroTik');

            // Verify entry is indeed at index 0; if RouterOS appended it, explicitly move to top
            $afterAdd = $client->query(new Query('/radius/print'))->read();
            $afterAdd = is_array($afterAdd) ? array_values(array_filter($afterAdd, fn ($r) => is_array($r) && ! empty($r['.id']))) : [];
            if (count($afterAdd) > 1) {
                $topId = $afterAdd[0]['.id'];
                $newId = null;
                foreach ($afterAdd as $entry) {
                    if (trim((string) ($entry['address'] ?? '')) === $radiusIp) {
                        $newId = $entry['.id'];
                        break;
                    }
                }
                if ($newId !== null && $newId !== $topId) {
                    $moveRes = $client->query(
                        (new Query('/radius/move'))
                            ->equal('numbers', $newId)
                            ->equal('destination', $topId)
                    )->read();
                    $this->assertNoTrap($moveRes, 'Memindahkan RADIUS client baru ke posisi paling atas');
                    $movedToTop = true;
                }
            }
        }

        // 2. Enable RADIUS Incoming (CoA / Disconnect)
        $client->query(
            (new Query('/radius/incoming/set'))
                ->equal('accept', 'yes')
                ->equal('port', (string) max(1, $coaPort))
        )->read();

        // 3. Synchronize Hotspot Server Profiles: /ip hotspot profile set [find name!="default"] use-radius=(yes|no)
        $hotspotProfilesUpdated = 0;
        $hotspotProfilesDisabled = 0;
        $wantHotspot = $enableHotspotRadius && in_array($serviceType, ['hotspot', 'both'], true);
        try {
            $hsProfiles = $client->query(new Query('/ip/hotspot/profile/print'))->read();
            if (is_array($hsProfiles)) {
                foreach ($hsProfiles as $hp) {
                    if (! is_array($hp) || empty($hp['.id']) || strtolower(trim((string) ($hp['name'] ?? ''))) === 'default') {
                        continue;
                    }
                    $qHs = (new Query('/ip/hotspot/profile/set'))
                        ->equal('.id', $hp['.id'])
                        ->equal('use-radius', $wantHotspot ? 'yes' : 'no');
                    if ($wantHotspot) {
                        $qHs->equal('radius-accounting', 'yes')
                            ->equal('radius-interim-update', '00:01:00');
                    }
                    $setHs = $client->query($qHs)->read();
                    if (is_array($setHs) && isset($setHs['after']['message'])) {
                        $qHsFallback = (new Query('/ip/hotspot/profile/set'))
                            ->equal('numbers', $hp['.id'])
                            ->equal('use-radius', $wantHotspot ? 'yes' : 'no');
                        if ($wantHotspot) {
                            $qHsFallback->equal('radius-accounting', 'yes')
                                ->equal('radius-interim-update', '00:01:00');
                        }
                        $client->query($qHsFallback)->read();
                    }
                    if ($wantHotspot) {
                        $hotspotProfilesUpdated++;
                    } else {
                        $hotspotProfilesDisabled++;
                    }
                }
            }

            // Ensure Hotspot Server has keepalive-timeout active when currently disabled ("none")
            // so clients that disconnect/switch Wi-Fi are automatically logged out by MikroTik
            if ($wantHotspot) {
                $hsServers = $client->query(new Query('/ip/hotspot/print'))->read();
                if (is_array($hsServers)) {
                    foreach ($hsServers as $hs) {
                        if (! is_array($hs) || empty($hs['.id'])) {
                            continue;
                        }
                        $ka = strtolower(trim((string) ($hs['keepalive-timeout'] ?? '')));
                        if ($ka === '' || $ka === 'none' || $ka === '0s' || $ka === '00:00:00') {
                            $client->query(
                                (new Query('/ip/hotspot/set'))
                                    ->equal('.id', $hs['.id'])
                                    ->equal('keepalive-timeout', '00:01:00')
                            )->read();
                        }
                    }
                }
            }
        } catch (Throwable) {
            // Router may not have hotspot package installed
        }

        // 4. Synchronize PPP AAA: /ppp aaa set use-radius=(yes|no)
        $wantPppoe = in_array($serviceType, ['pppoe', 'both'], true);
        try {
            if ($wantPppoe) {
                $pppRes = $client->query(
                    (new Query('/ppp/aaa/set'))
                        ->equal('use-radius', 'yes')
                        ->equal('accounting', 'yes')
                )->read();
                $this->assertNoTrap($pppRes, 'Mengaktifkan PPP AAA use-radius=yes');
            } else {
                $pppRes = $client->query(
                    (new Query('/ppp/aaa/set'))
                        ->equal('use-radius', 'no')
                )->read();
                $this->assertNoTrap($pppRes, 'Menonaktifkan PPP AAA use-radius=no');
            }
        } catch (Throwable) {
            // Router may not have ppp package installed
        }

        $details = [];
        if ($wantHotspot) {
            $details[] = $hotspotProfilesUpdated > 0
                ? "{$hotspotProfilesUpdated} Hotspot profile use-radius=yes"
                : 'Hotspot use-radius=yes';
        } elseif ($hotspotProfilesDisabled > 0) {
            $details[] = "{$hotspotProfilesDisabled} Hotspot profile use-radius=no";
        }
        $details[] = $wantPppoe ? 'PPP AAA use-radius=yes' : 'PPP AAA use-radius=no';

        return [
            'ok' => true,
            'action' => $action,
            'moved_to_top' => $movedToTop,
            'radius_server_ip' => $radiusIp,
            'service' => $serviceValue,
            'coa_port' => $coaPort,
            'hotspot_profiles_updated' => $hotspotProfilesUpdated,
            'hotspot_profiles_disabled' => $hotspotProfilesDisabled,
            'ppp_aaa_enabled' => $wantPppoe,
            'message' => sprintf(
                'RADIUS di MikroTik berhasil %s di posisi paling atas (Server: %s, Service: %s, CoA: %d, %s).',
                $action === 'updated' ? 'diperbarui' : 'ditambahkan',
                $radiusIp,
                $serviceValue,
                $coaPort,
                implode(', ', $details)
            ),
        ];
    }

    /**
     * Revert MikroTik RADIUS configuration back to default when removing a router from RadiusOps:
     * - /radius remove [find where address=<panel_ip>] (also matches RadiusOps comment or router secret)
     * - /radius incoming set accept=no
     * - /ip hotspot profile set [find name!="default"] use-radius=no
     * - /ppp aaa set use-radius=no
     *
     * Each step is isolated so a missing package or single trap never prevents the other resets.
     *
     * @param  string|array<int, string>|null  $radiusServerIps
     * @return array{removed_radius: int, hotspot_profiles_reset: int, incoming_disabled: bool, ppp_aaa_reset: bool, errors: array<int, string>}
     */
    public function removeRadiusConfig(string|array|null $radiusServerIps = null, ?string $radiusSecret = null): array
    {
        $client = $this->client();

        $candidateIps = [];
        foreach (is_array($radiusServerIps) ? $radiusServerIps : [$radiusServerIps] as $ip) {
            $trimmed = trim((string) ($ip ?? ''));
            if ($trimmed !== '') {
                $candidateIps[] = $trimmed;
            }
        }
        $candidateIps = array_values(array_unique($candidateIps));
        $secretMatch = trim((string) ($radiusSecret ?? ''));
        $errors = [];

        // 1. Remove matching /radius client entries (with .id + numbers fallback & verification)
        $removedRadius = 0;
        try {
            $entries = $client->query(new Query('/radius/print'))->read();
            if (is_array($entries)) {
                $idsToRemove = [];
                foreach ($entries as $entry) {
                    if (! is_array($entry) || empty($entry['.id'])) {
                        continue;
                    }
                    $addr = trim((string) ($entry['address'] ?? ''));
                    $comment = trim((string) ($entry['comment'] ?? ''));
                    $entrySecret = trim((string) ($entry['secret'] ?? ''));

                    $matchesIp = $addr !== '' && in_array($addr, $candidateIps, true);
                    $matchesComment = $comment !== '' && stripos($comment, 'RadiusOps') !== false;
                    $matchesSecret = $secretMatch !== '' && $entrySecret === $secretMatch;

                    if ($matchesIp || $matchesComment || $matchesSecret) {
                        $idsToRemove[] = ['id' => $entry['.id'], 'addr' => $addr];
                    }
                }

                foreach ($idsToRemove as $target) {
                    $rmRes = $client->query(
                        (new Query('/radius/remove'))
                            ->equal('.id', $target['id'])
                    )->read();

                    if (is_array($rmRes) && isset($rmRes['after']['message'])) {
                        $rmRes = $client->query(
                            (new Query('/radius/remove'))
                                ->equal('numbers', $target['id'])
                        )->read();
                    }

                    $this->assertNoTrap($rmRes, "Hapus /radius ({$target['addr']})");
                    $removedRadius++;
                }

                // Double-check if any targeted ID still remains (RouterOS v6 safety net)
                if (! empty($idsToRemove)) {
                    $remaining = $client->query(new Query('/radius/print'))->read();
                    if (is_array($remaining)) {
                        $targetIds = array_column($idsToRemove, 'id');
                        foreach ($remaining as $entry) {
                            if (is_array($entry) && ! empty($entry['.id']) && in_array($entry['.id'], $targetIds, true)) {
                                $client->query(
                                    (new Query('/radius/remove'))
                                        ->equal('numbers', $entry['.id'])
                                )->read();
                            }
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }

        // 2. Uncheck RADIUS Incoming: /radius incoming set accept=no
        $incomingDisabled = false;
        try {
            $incRes = $client->query(
                (new Query('/radius/incoming/set'))
                    ->equal('accept', 'no')
            )->read();
            $this->assertNoTrap($incRes, 'Nonaktifkan /radius/incoming');
            $incomingDisabled = true;
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }

        // 3. Reset all non-default Hotspot Server Profiles: /ip hotspot profile set [find name!="default"] use-radius=no
        $hotspotProfilesReset = 0;
        try {
            $hsProfiles = $client->query(new Query('/ip/hotspot/profile/print'))->read();
            if (is_array($hsProfiles)) {
                foreach ($hsProfiles as $hp) {
                    if (! is_array($hp) || empty($hp['.id']) || strtolower(trim((string) ($hp['name'] ?? ''))) === 'default') {
                        continue;
                    }
                    $hsRes = $client->query(
                        (new Query('/ip/hotspot/profile/set'))
                            ->equal('.id', $hp['.id'])
                            ->equal('use-radius', 'no')
                    )->read();
                    if (is_array($hsRes) && isset($hsRes['after']['message'])) {
                        $hsRes = $client->query(
                            (new Query('/ip/hotspot/profile/set'))
                                ->equal('numbers', $hp['.id'])
                                ->equal('use-radius', 'no')
                        )->read();
                    }
                    $this->assertNoTrap($hsRes, 'Reset Hotspot profile use-radius=no');
                    $hotspotProfilesReset++;
                }
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }

        // 4. Reset PPP AAA: /ppp aaa set use-radius=no
        $pppAaaReset = false;
        try {
            $pppRes = $client->query(
                (new Query('/ppp/aaa/set'))
                    ->equal('use-radius', 'no')
            )->read();
            $this->assertNoTrap($pppRes, 'Reset PPP AAA use-radius=no');
            $pppAaaReset = true;
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }

        return [
            'removed_radius' => $removedRadius,
            'hotspot_profiles_reset' => $hotspotProfilesReset,
            'incoming_disabled' => $incomingDisabled,
            'ppp_aaa_reset' => $pppAaaReset,
            'errors' => $errors,
        ];
    }

    /**
     * Create or update a MikroTik Hotspot User Profile with Add MAC Cookie & MAC Cookie Timeout.
     *
     * @return array<string, mixed>
     */
    public function syncHotspotUserProfile(
        string $profileName,
        bool $addMacCookie,
        ?string $macCookieTimeout = null,
        ?string $parentQueue = null,
    ): array {
        $client = $this->client();
        $name = trim($profileName);

        if ($name === '') {
            throw new RuntimeException('Nama MikroTik Hotspot User Profile tidak boleh kosong.');
        }

        $timeout = trim((string) ($macCookieTimeout ?? ''));
        $existing = $client->query(
            (new Query('/ip/hotspot/user/profile/print'))->where('name', $name)
        )->read();

        if (is_array($existing) && count($existing) > 0 && ! empty($existing[0]['.id'])) {
            $query = (new Query('/ip/hotspot/user/profile/set'))
                ->equal('.id', $existing[0]['.id'])
                ->equal('add-mac-cookie', $addMacCookie ? 'yes' : 'no');

            if ($addMacCookie && $timeout !== '') {
                $query->equal('mac-cookie-timeout', $timeout);
            }
            if ($parentQueue !== null && trim($parentQueue) !== '') {
                $query->equal('parent-queue', trim($parentQueue));
            }

            $res = $client->query($query)->read();
            $this->assertNoTrap($res, "Gagal memperbarui Hotspot User Profile '{$name}'");
            $action = 'updated';
        } else {
            $query = (new Query('/ip/hotspot/user/profile/add'))
                ->equal('name', $name)
                ->equal('add-mac-cookie', $addMacCookie ? 'yes' : 'no')
                ->equal('keepalive-timeout', '00:02:00')
                ->equal('status-autorefresh', '00:01:00');

            if ($addMacCookie && $timeout !== '') {
                $query->equal('mac-cookie-timeout', $timeout);
            }
            if ($parentQueue !== null && trim($parentQueue) !== '') {
                $query->equal('parent-queue', trim($parentQueue));
            }

            $res = $client->query($query)->read();
            $this->assertNoTrap($res, "Gagal membuat Hotspot User Profile '{$name}'");
            $action = 'added';
        }

        // Ensure Hotspot Server Profiles allow login-by mac-cookie when Add MAC Cookie is enabled
        if ($addMacCookie) {
            try {
                $serverProfiles = $client->query(new Query('/ip/hotspot/profile/print'))->read();
                if (is_array($serverProfiles)) {
                    foreach ($serverProfiles as $sp) {
                        if (empty($sp['.id']) || ($sp['name'] ?? '') === 'default') {
                            continue;
                        }
                        $loginBy = array_filter(array_map('trim', explode(',', (string) ($sp['login-by'] ?? ''))));
                        if (! in_array('mac-cookie', $loginBy, true)) {
                            $loginBy[] = 'mac-cookie';
                            $client->query(
                                (new Query('/ip/hotspot/profile/set'))
                                    ->equal('.id', $sp['.id'])
                                    ->equal('login-by', implode(',', $loginBy))
                            )->read();
                        }
                    }
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return [
            'ok' => true,
            'action' => $action,
            'profile' => $name,
            'add_mac_cookie' => $addMacCookie,
            'mac_cookie_timeout' => $timeout,
        ];
    }

    /**
     * Create or update a MikroTik PPP Profile (/ppp/profile) for PPPoE Mikrotik-Group inheritance.
     *
     * @return array<string, mixed>
     */
    public function syncPppProfile(
        string $profileName,
        ?string $localAddress = null,
        ?string $remotePool = null,
        ?bool $onlyOne = null,
    ): array {
        $client = $this->client();
        $name = trim($profileName);

        if ($name === '') {
            throw new RuntimeException('Nama MikroTik PPP Profile tidak boleh kosong.');
        }

        $local = trim((string) ($localAddress ?? ''));
        $remote = trim((string) ($remotePool ?? ''));

        $existing = $client->query(
            (new Query('/ppp/profile/print'))->where('name', $name)
        )->read();

        if (is_array($existing) && count($existing) > 0 && ! empty($existing[0]['.id'])) {
            $query = (new Query('/ppp/profile/set'))
                ->equal('.id', $existing[0]['.id']);

            if ($local !== '') {
                $query->equal('local-address', $local);
            }
            if ($remote !== '') {
                $query->equal('remote-address', $remote);
            }
            if ($onlyOne !== null) {
                $query->equal('only-one', $onlyOne ? 'yes' : 'no');
            }

            $res = $client->query($query)->read();
            $this->assertNoTrap($res, "Gagal memperbarui PPP Profile '{$name}'");
            $action = 'updated';
        } else {
            $query = (new Query('/ppp/profile/add'))
                ->equal('name', $name);

            if ($local !== '') {
                $query->equal('local-address', $local);
            }
            if ($remote !== '') {
                $query->equal('remote-address', $remote);
            }
            if ($onlyOne !== null) {
                $query->equal('only-one', $onlyOne ? 'yes' : 'no');
            }

            $res = $client->query($query)->read();
            $this->assertNoTrap($res, "Gagal membuat PPP Profile '{$name}'");
            $action = 'added';
        }

        return [
            'ok' => true,
            'action' => $action,
            'profile' => $name,
            'local_address' => $local ?: null,
            'remote_pool' => $remote ?: null,
            'only_one' => $onlyOne,
        ];
    }

    /**
     * Delete a MikroTik Hotspot User Profile (/ip/hotspot/user/profile) by name.
     *
     * @return array{ok: bool, deleted: bool, profile: string}
     */
    public function deleteHotspotUserProfile(string $profileName): array
    {
        $name = trim($profileName);
        if ($name === '' || strtolower($name) === 'default') {
            return ['ok' => true, 'deleted' => false, 'profile' => $name];
        }

        $client = $this->client();
        $existing = $client->query(
            (new Query('/ip/hotspot/user/profile/print'))->where('name', $name)
        )->read();

        $deleted = false;
        if (is_array($existing)) {
            foreach ($existing as $row) {
                if (! empty($row['.id']) && strtolower((string) ($row['name'] ?? '')) !== 'default') {
                    $client->query(
                        (new Query('/ip/hotspot/user/profile/remove'))->equal('.id', $row['.id'])
                    )->read();
                    $deleted = true;
                }
            }
        }

        return ['ok' => true, 'deleted' => $deleted, 'profile' => $name];
    }

    /**
     * Delete a MikroTik PPP Profile (/ppp/profile) by name.
     *
     * @return array{ok: bool, deleted: bool, profile: string}
     */
    public function deletePppProfile(string $profileName): array
    {
        $name = trim($profileName);
        if ($name === '' || in_array(strtolower($name), ['default', 'default-encryption'], true)) {
            return ['ok' => true, 'deleted' => false, 'profile' => $name];
        }

        $client = $this->client();
        $existing = $client->query(
            (new Query('/ppp/profile/print'))->where('name', $name)
        )->read();

        $deleted = false;
        if (is_array($existing)) {
            foreach ($existing as $row) {
                $rowName = strtolower((string) ($row['name'] ?? ''));
                if (! empty($row['.id']) && ! in_array($rowName, ['default', 'default-encryption'], true)) {
                    $client->query(
                        (new Query('/ppp/profile/remove'))->equal('.id', $row['.id'])
                    )->read();
                    $deleted = true;
                }
            }
        }

        return ['ok' => true, 'deleted' => $deleted, 'profile' => $name];
    }

    /**
     * Retrieve active sessions for PPPoE, Hotspot, or both.
     *
     * @return array{pppoe: array<int, array<string, mixed>>, hotspot: array<int, array<string, mixed>>, all: array<int, array<string, mixed>>}
     */
    public function getAllActiveSessions(string $serviceType = 'both'): array
    {
        $pppoe = [];
        $hotspot = [];

        if (in_array($serviceType, ['pppoe', 'both'], true)) {
            $pppoe = $this->getActivePpp();
        }

        if (in_array($serviceType, ['hotspot', 'both'], true)) {
            $hotspot = $this->getActiveHotspot();
        }

        return [
            'pppoe' => $pppoe,
            'hotspot' => $hotspot,
            'all' => array_merge($hotspot, $pppoe),
        ];
    }

    /**
     * Disconnect an active Hotspot or PPPoE session on MikroTik.
     *
     * @param  string       $username     RADIUS / MikroTik username to kick
     * @param  string|null  $serviceType  'hotspot', 'pppoe', or null (auto-detect both)
     * @param  string|null  $mikrotikId   Optional exact RouterOS .id (e.g. '*1A')
     * @return array<string, mixed>
     */
    public function kickActiveSession(
        string $username,
        ?string $serviceType = null,
        ?string $mikrotikId = null,
    ): array {
        $client = $this->client();
        $targets = [];

        $checkHotspot = $serviceType === null || $serviceType === '' || $serviceType === 'hotspot' || $serviceType === 'both';
        $checkPpp = $serviceType === null || $serviceType === '' || $serviceType === 'pppoe' || $serviceType === 'ppp' || $serviceType === 'both';

        if ($mikrotikId && $serviceType === 'hotspot') {
            $targets[] = ['path' => '/ip/hotspot/active/remove', 'id' => $mikrotikId, 'type' => 'hotspot'];
        } elseif ($mikrotikId && in_array($serviceType, ['pppoe', 'ppp'], true)) {
            $targets[] = ['path' => '/ppp/active/remove', 'id' => $mikrotikId, 'type' => 'pppoe'];
        } else {
            if ($checkHotspot) {
                $hsRows = $client->query(
                    (new Query('/ip/hotspot/active/print'))->where('user', $username)
                )->read();

                foreach ($hsRows as $row) {
                    if (! empty($row['.id'])) {
                        $targets[] = [
                            'path' => '/ip/hotspot/active/remove',
                            'id' => $row['.id'],
                            'type' => 'hotspot',
                        ];
                    }
                }
            }

            if ($checkPpp) {
                $pppRows = $client->query(
                    (new Query('/ppp/active/print'))->where('name', $username)
                )->read();

                foreach ($pppRows as $row) {
                    if (! empty($row['.id'])) {
                        $targets[] = [
                            'path' => '/ppp/active/remove',
                            'id' => $row['.id'],
                            'type' => 'pppoe',
                        ];
                    }
                }
            }
        }

        $removed = [];

        foreach ($targets as $target) {
            $client->query(
                (new Query($target['path']))->equal('.id', $target['id'])
            )->read();

            $removed[] = [
                'type' => $target['type'],
                'id' => $target['id'],
            ];
        }

        return [
            'kicked' => count($removed) > 0,
            'removed_count' => count($removed),
            'removed' => $removed,
            'username' => $username,
            'message' => count($removed) > 0
                ? sprintf('Berhasil memutus %d sesi aktif milik %s di MikroTik.', count($removed), $username)
                : sprintf('Tidak ada sesi aktif milik %s ditemukan di MikroTik (mungkin sudah terputus).', $username),
        ];
    }

    /**
     * Throw RuntimeException if RouterOS API returned a !trap error payload.
     */
    private function assertNoTrap(mixed $response, string $context): void
    {
        if (is_array($response) && isset($response['after']['message'])) {
            throw new RuntimeException("{$context}: {$response['after']['message']}");
        }
    }
}
