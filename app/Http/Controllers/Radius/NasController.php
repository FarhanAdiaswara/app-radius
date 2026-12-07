<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\Radius\Nas;
use App\Models\Router;
use App\Services\MikrotikProfileSyncService;
use App\Services\MikrotikService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class NasController extends Controller
{
    public const NAS_INDEX_CACHE_KEY = 'radiusops:nas:index_payload';

    public function __construct(
        private readonly MikrotikProfileSyncService $profileSync,
    ) {}

    public function index(): Response
    {
        // Short-TTL cached FreeRADIUS `nas` lookup (auto-invalidated on any NAS mutation)
        $nasSnapshot = Cache::remember(self::NAS_INDEX_CACHE_KEY, 30, function (): array {
            $radiusConnected = true;
            $radiusError = null;
            $nasByIp = [];

            try {
                $nasRows = Nas::query()->orderByDesc('id')->get(['id', 'nasname', 'shortname', 'ports', 'secret', 'description']);
                foreach ($nasRows as $n) {
                    $nasByIp[trim((string) $n->nasname)] = [
                        'id' => $n->id,
                        'nasname' => $n->nasname,
                        'shortname' => $n->shortname,
                        'ports' => (int) ($n->ports ?: 3799),
                        'secret' => $n->secret,
                        'description' => $n->description,
                    ];
                }
            } catch (Throwable $e) {
                $radiusConnected = false;
                $radiusError = $e->getMessage();
            }

            return [
                'radiusConnected' => $radiusConnected,
                'radiusError' => $radiusError,
                'nasByIp' => $nasByIp,
            ];
        });

        $radiusConnected = $nasSnapshot['radiusConnected'];
        $radiusError = $nasSnapshot['radiusError'];
        $nasByIp = $nasSnapshot['nasByIp'];

        $savedRadiusIp = AppSetting::getValue('radius_server_ip');
        if (! $savedRadiusIp) {
            $dbHost = (string) config('database.connections.radius.host', '');
            $savedRadiusIp = ($dbHost && $dbHost !== '127.0.0.1' && $dbHost !== 'localhost') ? $dbHost : '';
        }

        $routers = Router::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->map(function (Router $r) use ($nasByIp, $savedRadiusIp): array {
                $nasMatch = $nasByIp[trim($r->host)] ?? null;

                return [
                    'id' => $r->id,
                    'name' => $r->name,
                    'host' => $r->host,
                    'port' => (int) $r->port,
                    'username' => $r->username,
                    'timeout' => (int) $r->timeout,
                    'use_ssl' => (bool) $r->use_ssl,
                    'radius_secret' => (string) ($r->radius_secret ?? ''),
                    'radius_secret_masked' => $r->radius_secret ? str_repeat('•', min(8, strlen($r->radius_secret))) : '-',
                    'has_radius_secret' => ! empty($r->radius_secret),
                    'coa_port' => (int) ($r->coa_port ?: 3799),
                    'service_type' => $r->service_type,
                    'description' => $r->description,
                    'is_active' => (bool) $r->is_active,
                    'configure_mikrotik_radius' => (bool) $r->configure_mikrotik_radius,
                    'radius_server_ip' => $r->radius_server_ip ?: $savedRadiusIp,
                    'nas_synced' => $nasMatch !== null,
                    'nas_shortname' => $nasMatch['shortname'] ?? null,
                ];
            })
            ->values();

        return Inertia::render('Radius/NasClients', [
            'routers' => $routers,
            'radiusConnected' => $radiusConnected,
            'radiusError' => $radiusError,
            'defaultRadiusServerIp' => $savedRadiusIp,
        ]);
    }

    /**
     * Unified Create: saves MikroTik Router + FreeRADIUS NAS entry (+ optional MikroTik /radius setup) in one submit.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9][A-Za-z0-9.:-]*$/'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'username' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:255'],
            'timeout' => ['required', 'integer', 'min:1', 'max:30'],
            'use_ssl' => ['boolean'],
            'radius_secret' => ['required', 'string', 'max:60'],
            'coa_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'service_type' => ['required', 'in:hotspot,pppoe,both'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'configure_mikrotik_radius' => ['boolean'],
            'radius_server_ip' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9.:-]*$/'],
        ]);

        $configureMikrotik = (bool) ($validated['configure_mikrotik_radius'] ?? false);
        $radiusServerIp = trim((string) ($validated['radius_server_ip'] ?? ''));

        $router = Router::create([
            'name' => trim($validated['name']),
            'host' => trim($validated['host']),
            'port' => (int) $validated['port'],
            'username' => trim($validated['username']),
            'password' => $validated['password'],
            'timeout' => (int) $validated['timeout'],
            'use_ssl' => (bool) ($validated['use_ssl'] ?? ((int) $validated['port'] === 8729)),
            'radius_secret' => trim($validated['radius_secret']),
            'coa_port' => (int) $validated['coa_port'],
            'service_type' => $validated['service_type'],
            'description' => trim((string) ($validated['description'] ?? '')) ?: null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'configure_mikrotik_radius' => $configureMikrotik,
            'radius_server_ip' => $radiusServerIp !== '' ? $radiusServerIp : null,
        ]);

        return $this->syncAfterSave(
            router: $router,
            oldHost: null,
            configureMikrotik: $configureMikrotik,
            radiusServerIp: $radiusServerIp,
            verb: 'ditambahkan'
        );
    }

    /**
     * Unified Update: updates MikroTik Router + FreeRADIUS NAS entry (+ optional MikroTik /radius setup).
     */
    public function update(Request $request, Router $router): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9][A-Za-z0-9.:-]*$/'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'username' => ['required', 'string', 'max:120'],
            'password' => ['nullable', 'string', 'max:255'],
            'timeout' => ['required', 'integer', 'min:1', 'max:30'],
            'use_ssl' => ['boolean'],
            'radius_secret' => ['nullable', 'string', 'max:60'],
            'coa_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'service_type' => ['required', 'in:hotspot,pppoe,both'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'configure_mikrotik_radius' => ['boolean'],
            'radius_server_ip' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9.:-]*$/'],
        ]);

        $oldHost = $router->host;
        $configureMikrotik = (bool) ($validated['configure_mikrotik_radius'] ?? false);
        $radiusServerIp = trim((string) ($validated['radius_server_ip'] ?? ''));

        $updateData = [
            'name' => trim($validated['name']),
            'host' => trim($validated['host']),
            'port' => (int) $validated['port'],
            'username' => trim($validated['username']),
            'timeout' => (int) $validated['timeout'],
            'use_ssl' => (bool) ($validated['use_ssl'] ?? ((int) $validated['port'] === 8729)),
            'coa_port' => (int) $validated['coa_port'],
            'service_type' => $validated['service_type'],
            'description' => trim((string) ($validated['description'] ?? '')) ?: null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'configure_mikrotik_radius' => $configureMikrotik,
            'radius_server_ip' => $radiusServerIp !== '' ? $radiusServerIp : $router->radius_server_ip,
        ];

        if (! empty($validated['password'])) {
            $updateData['password'] = $validated['password'];
        }

        if (! empty($validated['radius_secret'])) {
            $updateData['radius_secret'] = trim($validated['radius_secret']);
        }

        $router->update($updateData);
        $this->profileSync->clearRouterBackoff($router);

        return $this->syncAfterSave(
            router: $router->fresh(),
            oldHost: $oldHost,
            configureMikrotik: $configureMikrotik,
            radiusServerIp: $radiusServerIp,
            verb: 'diperbarui'
        );
    }

    /**
     * Unified Delete: removes system-managed profiles & reverts RADIUS settings on MikroTik,
     * removes Router record, and deletes matching FreeRADIUS `nas` entry.
     */
    public function destroy(Router $router): RedirectResponse
    {
        $name = $router->name;
        $host = $router->host;
        $appHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $candidateRadiusIps = array_values(array_unique(array_filter([
            trim((string) ($router->radius_server_ip ?? '')),
            trim((string) AppSetting::getValue('radius_server_ip', '')),
            filter_var($appHost, FILTER_VALIDATE_IP) ? $appHost : '',
        ])));

        $notes = [];
        $warnings = [];

        // 1. Clean up system-managed profiles (rad-hs-* / rad-pppoe-*) on MikroTik before deleting router
        $cleanup = $this->profileSync->cleanupSystemProfilesFromRouter($router);
        if ($cleanup['deleted'] > 0) {
            $notes[] = "{$cleanup['deleted']} profil sistem (rad-hs-*/rad-pppoe-*) dihapus dari MikroTik";
        }
        if (! empty($cleanup['error'])) {
            $warnings[] = 'pembersihan profil di MikroTik gagal ('.$cleanup['error'].')';
        }

        // 2. Revert MikroTik RADIUS config (remove /radius client, disable incoming, set Hotspot & PPP AAA use-radius=no)
        try {
            $resetRes = MikrotikService::fromRouter($router, maxTimeout: 8)->removeRadiusConfig(
                radiusServerIps: $candidateRadiusIps,
                radiusSecret: $router->radius_secret,
            );
            $notes[] = sprintf(
                'RADIUS di MikroTik dikembalikan ke awal (%d client dihapus, Incoming %s, Hotspot %d profil & PPP AAA use-radius=no)',
                $resetRes['removed_radius'],
                $resetRes['incoming_disabled'] ? 'nonaktif' : 'gagal',
                $resetRes['hotspot_profiles_reset']
            );
            if (! empty($resetRes['errors'])) {
                $warnings[] = 'sebagian reset RADIUS MikroTik bermasalah ('.implode('; ', $resetRes['errors']).')';
            }
        } catch (Throwable $e) {
            $warnings[] = 'reset konfigurasi RADIUS di MikroTik gagal ('.$e->getMessage().')';
        }

        // 3. Remove matching FreeRADIUS `nas` entry & reload FreeRADIUS
        $nasDeleted = false;
        try {
            Nas::query()->where('nasname', $host)->delete();
            $nasDeleted = true;
        } catch (Throwable) {
            // Non-fatal if RADIUS DB is offline
        }

        $router->delete();
        $this->profileSync->forgetCatalogCache();
        Cache::forget(self::NAS_INDEX_CACHE_KEY);
        Cache::forget('radiusops:dashboard:summary');

        if ($nasDeleted) {
            $reload = $this->reloadFreeRadius();
            if ($reload['reloaded']) {
                $notes[] = 'FreeRADIUS otomatis di-reload';
            }
        }

        $suffix = ! empty($notes) ? ' & '.implode(' + ', $notes) : '';

        if (! empty($warnings)) {
            return redirect()
                ->route('radius.nas')
                ->with('warning', "Router & NAS \"{$name}\" ({$host}) berhasil dihapus{$suffix}, namun: ".implode('; ', $warnings).'.');
        }

        return redirect()
            ->route('radius.nas')
            ->with('success', "Router & NAS \"{$name}\" ({$host}) berhasil dihapus{$suffix}.");
    }

    /**
     * Test RouterOS API connection & fetch available MikroTik Hotspot Profiles.
     */
    public function testApi(Router $router): JsonResponse
    {
        $service = MikrotikService::fromRouter($router);
        $status = $service->testConnection();
        $profiles = [];

        if ($status['connected']) {
            try {
                $profiles = $service->getHotspotUserProfiles();
            } catch (Throwable $e) {
                $status['warning'] = 'Koneksi berhasil, gagal membaca Hotspot Profiles: '.$e->getMessage();
            }
        }

        return response()->json([
            'status' => $status,
            'profiles' => $profiles,
            'profiles_count' => count($profiles),
        ]);
    }

    /**
     * Push FreeRADIUS client config (/radius + CoA + Hotspot use-radius) directly to MikroTik via API.
     */
    public function configureMikrotik(Request $request, Router $router): RedirectResponse
    {
        $validated = $request->validate([
            'radius_server_ip' => ['required', 'string', 'max:128'],
        ], [
            'radius_server_ip.required' => 'Masukkan IP Server FreeRADIUS terlebih dahulu.',
        ]);

        $radiusIp = trim($validated['radius_server_ip']);
        AppSetting::setValue('radius_server_ip', $radiusIp);

        try {
            $res = MikrotikService::fromRouter($router)->configureRadius(
                radiusServerIp: $radiusIp,
                secret: (string) ($router->radius_secret ?: 'testing123'),
                serviceType: $router->service_type ?: 'both',
                coaPort: (int) ($router->coa_port ?: 3799),
            );

            $router->update([
                'configure_mikrotik_radius' => true,
                'radius_server_ip' => $radiusIp,
            ]);

            return redirect()
                ->route('radius.nas')
                ->with('success', $res['message']);
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.nas')
                ->with('error', 'Gagal konfigurasi RADIUS ke MikroTik: '.$e->getMessage());
        }
    }

    /**
     * One-click re-sync Router record into FreeRADIUS `nas` table.
     */
    public function syncFromRouter(Router $router): RedirectResponse
    {
        try {
            $this->upsertNasRecord($router);
            Cache::forget(self::NAS_INDEX_CACHE_KEY);
            Cache::forget('radiusops:dashboard:summary');
            $reload = $this->reloadFreeRadius();

            if (! empty($reload['warning'])) {
                return redirect()
                    ->route('radius.nas')
                    ->with('warning', "Router \"{$router->name}\" ({$router->host}) tersinkron ke tabel NAS, namun {$reload['warning']}.");
            }

            $suffix = $reload['reloaded'] ? ' & FreeRADIUS otomatis di-reload' : '';

            return redirect()
                ->route('radius.nas')
                ->with('success', "Router \"{$router->name}\" ({$router->host}) berhasil disinkronkan ke tabel NAS FreeRADIUS{$suffix}.");
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.nas')
                ->with('error', 'Gagal menyinkronkan ke tabel NAS FreeRADIUS: '.$e->getMessage());
        }
    }

    private function syncAfterSave(
        Router $router,
        ?string $oldHost,
        bool $configureMikrotik,
        string $radiusServerIp,
        string $verb,
    ): RedirectResponse {
        $warnings = [];
        $notes = [];

        // 1. Sync to FreeRADIUS `nas` table & reload FreeRADIUS daemon so new/updated NAS IP is accepted immediately
        $nasSynced = false;
        try {
            if ($oldHost && $oldHost !== $router->host) {
                Nas::query()->where('nasname', $oldHost)->delete();
            }
            $this->upsertNasRecord($router);
            $notes[] = 'tersinkron ke tabel NAS FreeRADIUS';
            $nasSynced = true;
        } catch (Throwable $e) {
            $warnings[] = 'tabel NAS FreeRADIUS gagal disinkronkan ('.$e->getMessage().')';
        }

        if ($nasSynced) {
            $reload = $this->reloadFreeRadius();
            if ($reload['reloaded']) {
                $notes[] = 'FreeRADIUS otomatis di-reload';
            } elseif (! empty($reload['warning'])) {
                $warnings[] = $reload['warning'];
            }
        }

        // 2. Optionally push /radius entry to MikroTik via RouterOS API
        if ($configureMikrotik && $radiusServerIp !== '') {
            AppSetting::setValue('radius_server_ip', $radiusServerIp);
            try {
                $mtRes = MikrotikService::fromRouter($router)->configureRadius(
                    radiusServerIp: $radiusServerIp,
                    secret: (string) ($router->radius_secret ?: 'testing123'),
                    serviceType: $router->service_type ?: 'both',
                    coaPort: (int) ($router->coa_port ?: 3799),
                );
                $notes[] = 'RADIUS di MikroTik berhasil dikonfigurasi';
            } catch (Throwable $e) {
                $warnings[] = 'setup RADIUS di MikroTik gagal ('.$e->getMessage().')';
            }
        }

        // 3. Auto-check & create missing system-managed profiles (rad-hs-* / rad-pppoe-*) on this router
        $this->profileSync->forgetCatalogCache();
        Cache::forget(self::NAS_INDEX_CACHE_KEY);
        Cache::forget('radiusops:dashboard:summary');
        if ($router->is_active) {
            $syncRes = $this->profileSync->syncSystemProfilesToRouter($router);
            if ($syncRes['created'] > 0) {
                $notes[] = "{$syncRes['created']} profil sistem otomatis ditambahkan ke MikroTik";
            }
            if (! empty($syncRes['error'])) {
                $warnings[] = 'auto-sync profil ke MikroTik gagal ('.$syncRes['error'].')';
            }
        }

        if (! empty($warnings)) {
            return redirect()
                ->route('radius.nas')
                ->with('warning', "Router \"{$router->name}\" berhasil {$verb}, namun: ".implode('; ', $warnings));
        }

        $suffix = ! empty($notes) ? ' & '.implode(' + ', $notes) : '';

        return redirect()
            ->route('radius.nas')
            ->with('success', "Router & NAS \"{$router->name}\" berhasil {$verb}{$suffix}.");
    }

    private function upsertNasRecord(Router $router): void
    {
        $shortname = substr(preg_replace('/[^A-Za-z0-9_-]/', '-', $router->name) ?: $router->host, 0, 32);

        Nas::updateOrCreate(
            ['nasname' => $router->host],
            [
                'shortname' => $shortname,
                'type' => 'other',
                'ports' => (int) ($router->coa_port ?: 3799),
                'secret' => (string) ($router->radius_secret ?: 'testing123'),
                'description' => $router->description ?: $router->name,
            ]
        );
    }

    /**
     * Restart FreeRADIUS so changes in the SQL `nas` table take effect immediately.
     *
     * @return array{reloaded: bool, warning: ?string}
     */
    private function reloadFreeRadius(): array
    {
        if (
            PHP_OS_FAMILY !== 'Linux'
            || app()->runningUnitTests()
            || ! config('services.freeradius.auto_reload', false)
        ) {
            return ['reloaded' => false, 'warning' => null];
        }

        $systemctl = is_executable('/usr/bin/systemctl') ? '/usr/bin/systemctl' : '/bin/systemctl';

        try {
            $result = Process::timeout(5)->run(['sudo', '-n', $systemctl, 'restart', 'freeradius']);

            if ($result->successful()) {
                return ['reloaded' => true, 'warning' => null];
            }

            return [
                'reloaded' => false,
                'warning' => 'FreeRADIUS belum otomatis di-reload (jalankan: sudo systemctl restart freeradius)',
            ];
        } catch (Throwable) {
            return [
                'reloaded' => false,
                'warning' => 'FreeRADIUS belum otomatis di-reload (jalankan: sudo systemctl restart freeradius)',
            ];
        }
    }
}
