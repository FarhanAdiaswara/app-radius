<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Router;
use App\Models\VpnHub;
use App\Models\VpnPeer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class BackupRestoreService
{
    public const FORMAT_VERSION = 1;

    private const ALLOWED_LOGO_EXTS = ['png', 'jpg', 'jpeg', 'webp'];

    private const RADIUS_CORE_TABLES = [
        'nas',
        'radcheck',
        'radreply',
        'radgroupcheck',
        'radgroupreply',
        'radusergroup',
    ];

    public function __construct(
        private readonly MikrotikProfileSyncService $profileSync,
    ) {}

    /**
     * Collect live record counts for the Backup & Restore UI.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        // Single SQL round-trip for all local panel table counts (instead of 8 separate COUNT queries)
        $countsRow = DB::selectOne('
            SELECT
                (SELECT COUNT(*) FROM routers) AS routers,
                (SELECT COUNT(*) FROM service_packages) AS profiles,
                (SELECT COUNT(*) FROM vouchers) AS vouchers,
                (SELECT COUNT(*) FROM pppoe_users) AS pppoe_users,
                (SELECT COUNT(*) FROM voucher_templates) AS templates,
                (SELECT COUNT(*) FROM hotspot_logos) AS logos,
                (SELECT COUNT(*) FROM app_settings) AS settings,
                (SELECT COUNT(*) FROM users) AS users
        ');

        $panel = [
            'routers' => (int) ($countsRow->routers ?? 0),
            'profiles' => (int) ($countsRow->profiles ?? 0),
            'vouchers' => (int) ($countsRow->vouchers ?? 0),
            'pppoe_users' => (int) ($countsRow->pppoe_users ?? 0),
            'templates' => (int) ($countsRow->templates ?? 0),
            'logos' => (int) ($countsRow->logos ?? 0),
            'settings' => (int) ($countsRow->settings ?? 0),
            'users' => (int) ($countsRow->users ?? 0),
        ];

        $radiusConnected = true;
        $radiusError = null;
        $radius = [
            'nas' => 0,
            'radcheck' => 0,
            'radreply' => 0,
            'radgroupcheck' => 0,
            'radgroupreply' => 0,
            'radusergroup' => 0,
            'radacct' => 0,
        ];

        try {
            $radDb = DB::connection('radius');
            foreach (array_keys($radius) as $table) {
                if (Schema::connection('radius')->hasTable($table)) {
                    $radius[$table] = (int) $radDb->table($table)->count();
                }
            }
        } catch (Throwable $e) {
            $radiusConnected = false;
            $radiusError = $e->getMessage();
        }

        $appHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $defaultServerIp = trim((string) AppSetting::getValue('radius_server_ip', ''));
        if ($defaultServerIp === '' && filter_var($appHost, FILTER_VALIDATE_IP)) {
            $defaultServerIp = $appHost;
        }

        return [
            'panel' => $panel,
            'radius' => $radius,
            'radiusConnected' => $radiusConnected,
            'radiusError' => $radiusError,
            'defaultRadiusServerIp' => $defaultServerIp,
        ];
    }

    /**
     * Create a portable gzip-compressed JSON backup archive (compatible across VMs & different APP_KEYs).
     *
     * @return array{filename: string, binary: string, manifest: array<string, mixed>}
     */
    public function createBackup(
        bool $includeRadacct = true,
        bool $includeUsers = false,
        ?string $createdBy = null,
    ): array {
        // 1. Export Panel Database (with decrypted router passwords so new VM can re-encrypt with its own APP_KEY)
        $routers = Router::query()
            ->orderBy('id')
            ->get()
            ->map(function (Router $r): array {
                $plainPassword = '';
                try {
                    $plainPassword = (string) $r->password;
                } catch (Throwable) {
                    $plainPassword = '';
                }

                return [
                    'id' => $r->id,
                    'name' => $r->name,
                    'host' => $r->host,
                    'port' => $r->port,
                    'username' => $r->username,
                    'password' => $plainPassword,
                    'password_plain' => true,
                    'timeout' => $r->timeout,
                    'use_ssl' => (bool) $r->use_ssl,
                    'radius_secret' => $r->radius_secret,
                    'coa_port' => $r->coa_port,
                    'service_type' => $r->service_type,
                    'description' => $r->description,
                    'is_active' => (bool) $r->is_active,
                    'configure_mikrotik_radius' => (bool) $r->configure_mikrotik_radius,
                    'radius_server_ip' => $r->radius_server_ip,
                    'created_at' => $r->created_at?->toDateTimeString(),
                    'updated_at' => $r->updated_at?->toDateTimeString(),
                ];
            })
            ->all();

        $vpnHubs = Schema::hasTable('vpn_hubs')
            ? VpnHub::query()->orderBy('id')->get()->map(function (VpnHub $h): array {
                $row = $h->getAttributes();
                foreach (['api_password', 'server_wg_private_key', 'l2tp_ipsec_secret', 'server_ppp_password'] as $encField) {
                    try {
                        $row[$encField] = $h->{$encField};
                    } catch (Throwable) {
                        $row[$encField] = null;
                    }
                }

                return $row;
            })->all()
            : [];

        $vpnPeers = Schema::hasTable('vpn_peers')
            ? VpnPeer::query()->orderBy('id')->get()->map(function (VpnPeer $p): array {
                $row = $p->getAttributes();
                foreach (['wg_private_key', 'ppp_password', 'api_password'] as $encField) {
                    try {
                        $row[$encField] = $p->{$encField};
                    } catch (Throwable) {
                        $row[$encField] = null;
                    }
                }

                return $row;
            })->all()
            : [];

        $vpnPortForwards = Schema::hasTable('vpn_port_forwards')
            ? $this->dumpTable('vpn_port_forwards')
            : [];

        $panelData = [
            'app_settings' => $this->dumpTable('app_settings'),
            'routers' => $routers,
            'service_packages' => $this->dumpTable('service_packages'),
            'vouchers' => $this->dumpTable('vouchers'),
            'pppoe_users' => $this->dumpTable('pppoe_users'),
            'voucher_templates' => $this->dumpTable('voucher_templates'),
            'hotspot_logos' => $this->dumpTable('hotspot_logos'),
            'vpn_hubs' => $vpnHubs,
            'vpn_peers' => $vpnPeers,
            'vpn_port_forwards' => $vpnPortForwards,
        ];

        if ($includeUsers) {
            $panelData['users'] = $this->dumpTable('users');
        }

        // 2. Export Logo Files (base64 encoded inside archive)
        $logoFiles = [];
        $disk = Storage::disk('public');
        foreach ($panelData['hotspot_logos'] as $logoRow) {
            $path = trim((string) ($logoRow['path'] ?? ''));
            if ($path === '' || ! $disk->exists($path)) {
                continue;
            }
            $bytes = $disk->get($path);
            if ($bytes === null || $bytes === '') {
                continue;
            }
            $logoFiles[] = [
                'path' => $path,
                'filename' => basename($path),
                'mime_type' => (string) ($logoRow['mime_type'] ?? ''),
                'content_base64' => base64_encode($bytes),
            ];
        }

        // 3. Export FreeRADIUS Database
        $radiusData = [];
        $radiusIncluded = false;
        try {
            $tables = self::RADIUS_CORE_TABLES;
            if ($includeRadacct) {
                $tables[] = 'radacct';
            }
            foreach ($tables as $table) {
                if (Schema::connection('radius')->hasTable($table)) {
                    $radiusData[$table] = $this->dumpTable($table, 'radius');
                }
            }
            $radiusIncluded = true;
        } catch (Throwable) {
            $radiusIncluded = false;
        }

        $manifest = [
            'app' => 'RadiusOps',
            'format_version' => self::FORMAT_VERSION,
            'created_at' => now()->toIso8601String(),
            'created_by' => $createdBy ?: 'admin',
            'source_url' => (string) config('app.url'),
            'options' => [
                'include_radacct' => $includeRadacct,
                'include_users' => $includeUsers,
                'radius_included' => $radiusIncluded,
            ],
            'counts' => [
                'routers' => count($panelData['routers']),
                'service_packages' => count($panelData['service_packages']),
                'vouchers' => count($panelData['vouchers']),
                'pppoe_users' => count($panelData['pppoe_users']),
                'voucher_templates' => count($panelData['voucher_templates']),
                'hotspot_logos' => count($panelData['hotspot_logos']),
                'logo_files' => count($logoFiles),
                'app_settings' => count($panelData['app_settings']),
                'users' => count($panelData['users'] ?? []),
                'radcheck' => count($radiusData['radcheck'] ?? []),
                'radusergroup' => count($radiusData['radusergroup'] ?? []),
                'nas' => count($radiusData['nas'] ?? []),
                'radacct' => count($radiusData['radacct'] ?? []),
            ],
        ];

        $payload = [
            'manifest' => $manifest,
            'panel' => $panelData,
            'radius' => $radiusData,
            'files' => [
                'logos' => $logoFiles,
            ],
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Gagal mengodekan data backup ke JSON: '.json_last_error_msg());
        }

        $binary = gzencode($json, 6);
        if ($binary === false) {
            throw new RuntimeException('Gagal mengompres file backup (gzip).');
        }

        $filename = 'radiusops-backup-'.now()->format('Ymd-His').'.json.gz';

        return [
            'filename' => $filename,
            'binary' => $binary,
            'manifest' => $manifest,
        ];
    }

    /**
     * Parse and validate an uploaded backup file (.json.gz or .json).
     *
     * @return array<string, mixed>
     */
    public function parseBackup(string $rawContent): array
    {
        if ($rawContent === '') {
            throw new RuntimeException('File backup kosong.');
        }

        $json = $rawContent;
        // Detect gzip magic bytes (0x1f 0x8b)
        if (str_starts_with($rawContent, "\x1f\x8b")) {
            $decoded = @gzdecode($rawContent);
            if ($decoded === false) {
                throw new RuntimeException('File backup gzip rusak atau tidak valid.');
            }
            $json = $decoded;
        }

        $payload = json_decode($json, true);
        if (! is_array($payload)) {
            throw new RuntimeException('Format file backup tidak valid (bukan JSON RadiusOps).');
        }

        $manifest = $payload['manifest'] ?? null;
        if (! is_array($manifest) || ($manifest['app'] ?? null) !== 'RadiusOps') {
            throw new RuntimeException('File ini bukan file backup resmi RadiusOps.');
        }

        if (! isset($payload['panel']) || ! is_array($payload['panel'])) {
            throw new RuntimeException('Struktur data panel tidak ditemukan di dalam file backup.');
        }

        return $payload;
    }

    /**
     * Restore a parsed backup into the Panel DB, uploaded logo files, and FreeRADIUS DB.
     *
     * @param  array{
     *     restore_radius?: bool,
     *     restore_radacct?: bool,
     *     restore_users?: bool,
     *     new_radius_server_ip?: ?string,
     *     push_mikrotik?: bool,
     *     current_user_id?: ?int
     * }  $options
     * @return array<string, mixed>
     */
    public function restoreBackup(string $rawContent, array $options = []): array
    {
        $payload = $this->parseBackup($rawContent);
        $panel = $payload['panel'];
        $radius = is_array($payload['radius'] ?? null) ? $payload['radius'] : [];
        $logoFiles = is_array($payload['files']['logos'] ?? null) ? $payload['files']['logos'] : [];

        $restoreRadius = (bool) ($options['restore_radius'] ?? true);
        $restoreRadacct = (bool) ($options['restore_radacct'] ?? true);
        $restoreUsers = (bool) ($options['restore_users'] ?? false);
        $newRadiusServerIp = trim((string) ($options['new_radius_server_ip'] ?? ''));
        $pushMikrotik = (bool) ($options['push_mikrotik'] ?? false);
        $currentUserId = $options['current_user_id'] ?? null;

        $warnings = [];
        $restoredPanelCounts = [];

        // Preserve currently logged-in admin account if restoring users table so admin never gets locked out
        $currentAdminRow = null;
        if ($restoreUsers && $currentUserId !== null) {
            $currentAdminRow = DB::table('users')->where('id', $currentUserId)->first();
        }

        // 1. Restore Panel Database cleanly inside a transaction
        Schema::disableForeignKeyConstraints();
        try {
            DB::transaction(function () use (
                $panel,
                $restoreUsers,
                $currentAdminRow,
                $newRadiusServerIp,
                &$restoredPanelCounts
            ): void {
                // App settings
                $restoredPanelCounts['app_settings'] = $this->replaceTable('app_settings', $panel['app_settings'] ?? []);

                // Routers (re-encrypt plaintext password with THIS VM's APP_KEY)
                $routerRows = [];
                foreach (($panel['routers'] ?? []) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $plainPass = (string) ($row['password'] ?? '');
                    unset($row['password_plain']);
                    $row['password'] = $plainPass !== '' ? Crypt::encryptString($plainPass) : Crypt::encryptString('');
                    if ($newRadiusServerIp !== '') {
                        $row['radius_server_ip'] = $newRadiusServerIp;
                    }
                    $routerRows[] = $row;
                }
                $restoredPanelCounts['routers'] = $this->replaceTable('routers', $routerRows);

                // Service packages (profiles)
                $restoredPanelCounts['service_packages'] = $this->replaceTable('service_packages', $panel['service_packages'] ?? []);

                // Vouchers & PPPoE Users
                $restoredPanelCounts['vouchers'] = $this->replaceTable('vouchers', $panel['vouchers'] ?? []);
                $restoredPanelCounts['pppoe_users'] = $this->replaceTable('pppoe_users', $panel['pppoe_users'] ?? []);

                // Voucher Templates (always re-sanitize HTML & CSS on restore against tampered backups)
                $templateRows = [];
                foreach (($panel['voucher_templates'] ?? []) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    if (isset($row['html_content'])) {
                        $row['html_content'] = TemplateSanitizer::sanitizeHtml((string) $row['html_content']);
                    }
                    if (isset($row['css_content'])) {
                        $row['css_content'] = TemplateSanitizer::sanitizeCss((string) $row['css_content']);
                    }
                    $templateRows[] = $row;
                }
                $restoredPanelCounts['voucher_templates'] = $this->replaceTable('voucher_templates', $templateRows);

                // Hotspot Logos metadata
                $restoredPanelCounts['hotspot_logos'] = $this->replaceTable('hotspot_logos', $panel['hotspot_logos'] ?? []);

                // VPN Hubs & Peers (re-encrypt sensitive fields with THIS VM's APP_KEY)
                if (Schema::hasTable('vpn_hubs') && array_key_exists('vpn_hubs', $panel)) {
                    $hubRows = [];
                    foreach (($panel['vpn_hubs'] ?? []) as $row) {
                        if (! is_array($row)) {
                            continue;
                        }
                        foreach (['api_password', 'server_wg_private_key', 'l2tp_ipsec_secret', 'server_ppp_password'] as $encField) {
                            if (isset($row[$encField]) && $row[$encField] !== null && $row[$encField] !== '') {
                                $row[$encField] = Crypt::encryptString((string) $row[$encField]);
                            }
                        }
                        $hubRows[] = $row;
                    }
                    $restoredPanelCounts['vpn_hubs'] = $this->replaceTable('vpn_hubs', $hubRows);
                }

                if (Schema::hasTable('vpn_peers') && array_key_exists('vpn_peers', $panel)) {
                    $peerRows = [];
                    foreach (($panel['vpn_peers'] ?? []) as $row) {
                        if (! is_array($row)) {
                            continue;
                        }
                        foreach (['wg_private_key', 'ppp_password', 'api_password'] as $encField) {
                            if (isset($row[$encField]) && $row[$encField] !== null && $row[$encField] !== '') {
                                $row[$encField] = Crypt::encryptString((string) $row[$encField]);
                            }
                        }
                        $peerRows[] = $row;
                    }
                    $restoredPanelCounts['vpn_peers'] = $this->replaceTable('vpn_peers', $peerRows);
                }

                if (Schema::hasTable('vpn_port_forwards') && array_key_exists('vpn_port_forwards', $panel)) {
                    $restoredPanelCounts['vpn_port_forwards'] = $this->replaceTable('vpn_port_forwards', $panel['vpn_port_forwards'] ?? []);
                }

                // Optional: Admin/Operator Users
                if ($restoreUsers && ! empty($panel['users']) && is_array($panel['users'])) {
                    $userRows = $panel['users'];
                    if ($currentAdminRow !== null) {
                        $exists = false;
                        foreach ($userRows as $u) {
                            if (
                                ($u['username'] ?? null) === $currentAdminRow->username
                                || ($u['email'] ?? null) === $currentAdminRow->email
                            ) {
                                $exists = true;
                                break;
                            }
                        }
                        if (! $exists) {
                            $keep = (array) $currentAdminRow;
                            unset($keep['id']);
                            $userRows[] = $keep;
                        }
                    }
                    $restoredPanelCounts['users'] = $this->replaceTable('users', $userRows);
                }

                // Update radius_server_ip setting if new VM IP was provided
                if ($newRadiusServerIp !== '') {
                    DB::table('app_settings')->updateOrInsert(
                        ['key' => 'radius_server_ip'],
                        ['value' => $newRadiusServerIp, 'updated_at' => now(), 'created_at' => now()]
                    );
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        // 2. Restore Logo Files safely (strict image validation, no path traversal, no SVG/PHP)
        $logosRestored = 0;
        $disk = Storage::disk('public');
        foreach ($logoFiles as $file) {
            if (! is_array($file) || empty($file['content_base64'])) {
                continue;
            }
            $safeName = basename((string) ($file['filename'] ?? $file['path'] ?? ''));
            $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
            if ($safeName === '' || ! in_array($ext, self::ALLOWED_LOGO_EXTS, true)) {
                continue;
            }
            $bytes = base64_decode((string) $file['content_base64'], true);
            if ($bytes === false || $bytes === '' || @getimagesizefromstring($bytes) === false) {
                continue;
            }
            $targetPath = 'logos/'.$safeName;
            $disk->put($targetPath, $bytes);
            $logosRestored++;
        }

        // 3. Restore FreeRADIUS Database
        $restoredRadiusCounts = [];
        $freeradiusReloaded = false;
        if ($restoreRadius && ! empty($radius)) {
            try {
                $tablesToRestore = self::RADIUS_CORE_TABLES;
                if ($restoreRadacct && array_key_exists('radacct', $radius)) {
                    $tablesToRestore[] = 'radacct';
                }

                foreach ($tablesToRestore as $table) {
                    if (! array_key_exists($table, $radius) || ! Schema::connection('radius')->hasTable($table)) {
                        continue;
                    }
                    $restoredRadiusCounts[$table] = $this->replaceTable($table, $radius[$table], 'radius');
                }

                // Reload FreeRADIUS daemon so restored NAS clients take effect immediately
                $freeradiusReloaded = $this->reloadFreeRadius();
                if (! $freeradiusReloaded && PHP_OS_FAMILY === 'Linux' && ! app()->runningUnitTests()) {
                    $warnings[] = 'FreeRADIUS perlu di-restart manual (sudo systemctl restart freeradius) agar daftar NAS baru aktif';
                }
            } catch (Throwable $e) {
                $warnings[] = 'Restore database FreeRADIUS gagal: '.$e->getMessage();
            }
        }

        // 4. Flush application & MikroTik catalog caches
        AppSetting::forgetCache();
        $this->profileSync->forgetCatalogCache();
        Cache::forget('radius:mikrotik_catalog');
        Cache::forget('radiusops:nas:index_payload');
        Cache::forget('radiusops:dashboard:summary');

        // 5. Optional: push new VM IP to all active MikroTik routers immediately
        $mikrotikUpdated = 0;
        if ($pushMikrotik && $newRadiusServerIp !== '') {
            $activeRouters = Router::query()->where('is_active', true)->orderBy('id')->get();
            foreach ($activeRouters as $router) {
                try {
                    MikrotikService::fromRouter($router, maxTimeout: 4)->configureRadius(
                        radiusServerIp: $newRadiusServerIp,
                        secret: (string) ($router->radius_secret ?: 'testing123'),
                        serviceType: $router->service_type ?: 'both',
                        coaPort: (int) ($router->coa_port ?: 3799),
                    );
                    $mikrotikUpdated++;
                } catch (Throwable $e) {
                    $warnings[] = "Update IP RADIUS ke MikroTik {$router->name} gagal ({$e->getMessage()})";
                }
            }
        }

        return [
            'panel' => $restoredPanelCounts,
            'radius' => $restoredRadiusCounts,
            'logos_restored' => $logosRestored,
            'freeradius_reloaded' => $freeradiusReloaded,
            'mikrotik_updated' => $mikrotikUpdated,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function dumpTable(string $table, ?string $connection = null): array
    {
        $db = $connection ? DB::connection($connection) : DB::connection();

        return $db->table($table)
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
    }

    /**
     * Replace all rows in a table with chunked bulk inserts, filtering to valid existing columns.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function replaceTable(string $table, array $rows, ?string $connection = null): int
    {
        $schema = $connection ? Schema::connection($connection) : Schema::connection(null);
        if (! $schema->hasTable($table)) {
            return 0;
        }

        $db = $connection ? DB::connection($connection) : DB::connection();
        $columns = array_flip($schema->getColumnListing($table));

        $db->table($table)->delete();

        $cleanRows = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $filtered = array_intersect_key($row, $columns);
            if (! empty($filtered)) {
                $cleanRows[] = $filtered;
            }
        }

        if (empty($cleanRows)) {
            return 0;
        }

        foreach (array_chunk($cleanRows, 500) as $chunk) {
            $db->table($table)->insert($chunk);
        }

        return count($cleanRows);
    }

    private function reloadFreeRadius(): bool
    {
        if (
            PHP_OS_FAMILY !== 'Linux'
            || app()->runningUnitTests()
            || ! config('services.freeradius.auto_reload', false)
        ) {
            return false;
        }

        $systemctl = is_executable('/usr/bin/systemctl') ? '/usr/bin/systemctl' : '/bin/systemctl';

        try {
            $res = Process::timeout(5)->run(['sudo', '-n', $systemctl, 'restart', 'freeradius']);

            return $res->successful();
        } catch (Throwable) {
            return false;
        }
    }
}
