<?php

namespace App\Http\Controllers\Radius;

use App\Events\RadiusSessionUpdated;
use App\Http\Controllers\Controller;
use App\Models\Radius\Radacct;
use App\Models\Router;
use App\Services\MikrotikService;
use App\Services\SessionReconcilerService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class SessionController extends Controller
{
    public function __construct(
        private readonly SessionReconcilerService $reconciler,
    ) {}

    public function index(Request $request): Response
    {
        $routers = Router::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $selectedRouter = $this->resolveRouter($request, $routers);
        $this->reconciler->reconcile($selectedRouter, force: false, throttleSeconds: 10);
        $data = $this->collectSessionSnapshot($selectedRouter, $routers->pluck('name', 'host')->all());

        return Inertia::render('Radius/Sessions', [
            'routers' => $routers->map(fn (Router $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'host' => $r->host,
                'port' => $r->port,
                'username' => $r->username,
                'timeout' => $r->timeout,
                'use_ssl' => (bool) $r->use_ssl,
                'coa_port' => $r->coa_port,
                'service_type' => $r->service_type,
                'description' => $r->description,
                'is_active' => (bool) $r->is_active,
            ])->values(),
            'selectedRouterId' => $selectedRouter?->id,
            ...$data,
        ]);
    }

    /**
     * JSON sync/stream endpoint used by realtime Echo refreshes and automatic polling fallback.
     */
    public function stream(Request $request): JsonResponse
    {
        $routers = Router::query()->orderByDesc('is_active')->orderBy('name')->get();
        $selectedRouter = $this->resolveRouter($request, $routers);

        $forceReconcile = $request->boolean('broadcast') || $request->boolean('force');
        $this->reconciler->reconcile($selectedRouter, force: $forceReconcile, throttleSeconds: 10);

        $snapshot = $this->collectSessionSnapshot($selectedRouter, $routers->pluck('name', 'host')->all());

        if ($request->boolean('broadcast')) {
            $this->safeBroadcast('sync', [
                'router_id' => $selectedRouter?->id,
                'sessions' => $snapshot['sessions'],
                'summary' => $snapshot['summary'],
                'radiusStatus' => $snapshot['radiusStatus'],
                'lastSyncedAt' => $snapshot['lastSyncedAt'],
                'message' => 'Data sesi RADIUS berhasil disinkronkan.',
            ]);
        }

        return response()->json([
            'selectedRouterId' => $selectedRouter?->id,
            ...$snapshot,
        ]);
    }

    /**
     * Fetch recent RADIUS Accounting History (`radacct` online + finished rows).
     */
    public function history(Request $request): JsonResponse
    {
        $limit = min(1000, max(50, $request->integer('limit', 500)));
        $routerNameByHost = Router::query()->pluck('name', 'host')->all();

        try {
            $rows = Radacct::query()
                ->orderByDesc('radacctid')
                ->limit($limit)
                ->get([
                    'radacctid',
                    'acctsessionid',
                    'username',
                    'nasipaddress',
                    'nasportid',
                    'nasporttype',
                    'framedprotocol',
                    'servicetype',
                    'framedipaddress',
                    'callingstationid',
                    'acctstarttime',
                    'acctstoptime',
                    'acctsessiontime',
                    'acctinputoctets',
                    'acctoutputoctets',
                    'acctterminatecause',
                ]);

            $items = [];
            $finishedCount = 0;

            foreach ($rows as $row) {
                $isOnline = $row->acctstoptime === null;
                if (! $isOnline) {
                    $finishedCount++;
                }

                $startTime = $row->acctstarttime ? Carbon::parse($row->acctstarttime) : null;
                $elapsed = (int) ($row->acctsessiontime ?? 0);
                if ($elapsed <= 0 && $startTime) {
                    $endRef = $row->acctstoptime ? Carbon::parse($row->acctstoptime) : now();
                    $elapsed = max(0, (int) $startTime->diffInSeconds($endRef));
                }

                $nasIp = $row->nasipaddress ?: '-';
                $serviceType = $this->detectServiceType(
                    $row->framedprotocol,
                    $row->servicetype,
                    $row->nasporttype,
                    $row->nasportid
                );

                $items[] = [
                    'radacct_id' => (int) $row->radacctid,
                    'acctsessionid' => $row->acctsessionid,
                    'username' => (string) $row->username,
                    'service_type' => $serviceType,
                    'nas_ip' => $nasIp,
                    'nas_name' => $routerNameByHost[$nasIp] ?? $nasIp,
                    'framed_ip' => $row->framedipaddress ?: '-',
                    'caller_id' => $row->callingstationid ?: '-',
                    'start_time' => $startTime ? $startTime->format('Y-m-d H:i:s') : '-',
                    'stop_time' => $row->acctstoptime ? Carbon::parse($row->acctstoptime)->format('Y-m-d H:i:s') : null,
                    'uptime_seconds' => $elapsed,
                    'input_octets' => (int) ($row->acctinputoctets ?? 0),
                    'output_octets' => (int) ($row->acctoutputoctets ?? 0),
                    'is_online' => $isOnline,
                    'status' => $isOnline ? 'Online' : (trim((string) ($row->acctterminatecause ?? '')) ?: 'Stopped'),
                ];
            }

            return response()->json([
                'success' => true,
                'history' => $items,
                'total' => count($items),
                'finished_count' => $finishedCount,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'history' => [],
                'total' => 0,
                'finished_count' => 0,
                'message' => 'Gagal membaca riwayat radacct FreeRADIUS: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete a single finished accounting history row from FreeRADIUS `radacct`.
     */
    public function destroyHistory(int $radacctId): JsonResponse
    {
        try {
            $deleted = Radacct::query()
                ->where('radacctid', $radacctId)
                ->whereNotNull('acctstoptime')
                ->delete();

            if ($deleted === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data riwayat tidak ditemukan atau sesi masih berstatus Online.',
                ], 422);
            }

            return response()->json([
                'success' => true,
                'deleted_id' => $radacctId,
                'message' => 'Riwayat accounting berhasil dihapus.',
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus riwayat accounting: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Clear all finished accounting history rows from FreeRADIUS `radacct` (keeps Online sessions intact).
     */
    public function clearHistory(): JsonResponse
    {
        try {
            $deletedCount = Radacct::query()->finished()->delete();

            return response()->json([
                'success' => true,
                'deleted_count' => $deletedCount,
                'message' => $deletedCount > 0
                    ? "{$deletedCount} riwayat accounting berhasil dibersihkan (sesi Online tetap aman)."
                    : 'Tidak ada riwayat accounting selesai yang perlu dihapus.',
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal membersihkan riwayat accounting: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Test MikroTik connection and retrieve interface list + active PPPoE/Hotspot counts.
     */
    public function checkMikrotik(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'router_id' => ['nullable', 'integer', 'exists:routers,id'],
        ]);

        $router = isset($validated['router_id'])
            ? Router::find($validated['router_id'])
            : Router::query()->where('is_active', true)->first();

        if (! $router) {
            return response()->json([
                'mikrotikStatus' => [
                    'connected' => false,
                    'host' => null,
                    'port' => null,
                    'ssl' => false,
                    'error' => 'Belum ada router MikroTik yang dipilih atau dikonfigurasi.',
                ],
                'interfaces' => [],
                'activeCounts' => ['hotspot' => 0, 'pppoe' => 0],
            ]);
        }

        $service = MikrotikService::fromRouter($router);
        $status = $service->testConnection();
        $interfaces = [];
        $activeCounts = ['hotspot' => 0, 'pppoe' => 0];

        if ($status['connected']) {
            try {
                $interfaces = $service->getInterfaces();
            } catch (Throwable $e) {
                $status['warning'] = 'Koneksi berhasil, tetapi gagal membaca daftar interface: '.$e->getMessage();
            }

            try {
                $active = $service->getAllActiveSessions($router->service_type ?? 'both');
                $activeCounts = [
                    'hotspot' => count($active['hotspot']),
                    'pppoe' => count($active['pppoe']),
                ];
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return response()->json([
            'router' => [
                'id' => $router->id,
                'name' => $router->name,
                'host' => $router->host,
                'port' => $router->port,
            ],
            'mikrotikStatus' => $status,
            'interfaces' => $interfaces,
            'activeCounts' => $activeCounts,
            'checkedAt' => now()->toIso8601String(),
        ]);
    }

    /**
     * Disconnect an active user session on MikroTik and close the open radacct record if present.
     */
    public function kick(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'router_id' => ['nullable', 'integer', 'exists:routers,id'],
            'nas_ip' => ['nullable', 'string', 'max:64'],
            'service_type' => ['nullable', 'in:hotspot,pppoe,both'],
            'mikrotik_id' => ['nullable', 'string', 'max:64'],
            'radacct_id' => ['nullable', 'integer'],
        ]);

        $username = $validated['username'];
        $router = null;
        if (! empty($validated['router_id'])) {
            $router = Router::find($validated['router_id']);
        } elseif (! empty($validated['nas_ip']) && $validated['nas_ip'] !== '-') {
            $router = Router::query()->where('host', trim($validated['nas_ip']))->first();
        }
        if (! $router) {
            $router = Router::query()->where('is_active', true)->first();
        }

        $mikrotikResult = null;
        $mikrotikError = null;
        $radacctClosed = false;
        $radacctError = null;

        // 1. Kick session directly on MikroTik via RouterOS API
        if ($router) {
            try {
                $mikrotikResult = MikrotikService::fromRouter($router)->kickActiveSession(
                    username: $username,
                    serviceType: $validated['service_type'] ?? null,
                    mikrotikId: $validated['mikrotik_id'] ?? null,
                );
            } catch (Throwable $e) {
                $mikrotikError = $e->getMessage();
            }
        } else {
            $mikrotikError = 'Tidak ada router MikroTik yang dipilih untuk memutus sesi.';
        }

        // 2. Mark active radacct session as terminated if RADIUS DB is reachable
        try {
            $query = Radacct::query()
                ->where('username', $username)
                ->whereNull('acctstoptime');

            if (! empty($validated['radacct_id'])) {
                $query->where('radacctid', $validated['radacct_id']);
            }

            $affected = $query->update([
                'acctstoptime' => now(),
                'acctterminatecause' => 'Admin-Reset',
            ]);

            $radacctClosed = $affected > 0;
        } catch (Throwable $e) {
            $radacctError = 'Database RADIUS tidak dapat diperbarui: '.$e->getMessage();
        }

        $succeeded = ($mikrotikResult['kicked'] ?? false) || $radacctClosed;

        // Refresh snapshot for immediate response & broadcast
        $snapshot = $this->collectSessionSnapshot($router);

        $message = $mikrotikResult['message'] ?? null;
        if (! $message && $radacctClosed) {
            $message = "Sesi {$username} ditandai selesai pada tabel radacct.";
        } elseif (! $message) {
            $message = $mikrotikError ?: $radacctError ?: "Gagal memutus sesi {$username}.";
        }

        // Broadcast realtime update over Laravel Reverb (safe fallback if Reverb server is stopped)
        $this->safeBroadcast('kick', [
            'router_id' => $router?->id,
            'username' => $username,
            'kicked' => $succeeded,
            'sessions' => $snapshot['sessions'],
            'summary' => $snapshot['summary'],
            'radiusStatus' => $snapshot['radiusStatus'],
            'lastSyncedAt' => $snapshot['lastSyncedAt'],
            'message' => $message,
        ]);

        return response()->json([
            'success' => $succeeded,
            'message' => $message,
            'mikrotik' => $mikrotikResult,
            'mikrotik_error' => $mikrotikError,
            'radacct_closed' => $radacctClosed,
            'radacct_error' => $radacctError,
            ...$snapshot,
        ], ($mikrotikError && ! $succeeded) ? 502 : 200);
    }

    /**
     * Public helper for background watcher command (`radius:watch-sessions`).
     *
     * @return array<string, mixed>
     */
    public function buildGlobalSnapshot(): array
    {
        return $this->collectSessionSnapshot(null);
    }

    /**
     * Collect active sessions from FreeRADIUS radacct and enrich with MikroTik live active sessions.
     *
     * @param  array<string, string>|null  $routerNameByHost
     * @return array<string, mixed>
     */
    private function collectSessionSnapshot(?Router $router, ?array $routerNameByHost = null): array
    {
        $radiusStatus = [
            'connected' => true,
            'host' => config('database.connections.radius.host'),
            'port' => config('database.connections.radius.port'),
            'database' => config('database.connections.radius.database'),
            'error' => null,
        ];

        $mikrotikStatus = [
            'mode' => $router ? 'single' : 'all',
            'connected' => $router === null,
            'host' => $router?->host,
            'port' => $router?->port,
            'ssl' => (bool) ($router?->use_ssl ?? false),
            'identity' => null,
            'version' => null,
            'board_name' => null,
            'uptime' => null,
            'cpu_load' => null,
            'latency_ms' => null,
            'error' => null,
        ];

        $radacctSessions = [];
        $routerNameByHost ??= Router::query()->pluck('name', 'host')->all();

        // 1. Read active sessions EXCLUSIVELY from FreeRADIUS database (`radacct` where acctstoptime IS NULL)
        try {
            $radQuery = Radacct::query()
                ->active()
                ->orderByDesc('acctstarttime')
                ->limit(500);

            if ($router) {
                $radQuery->where('nasipaddress', $router->host);
            }

            $rows = $radQuery->get([
                'radacctid',
                'acctsessionid',
                'username',
                'nasipaddress',
                'nasportid',
                'nasporttype',
                'framedprotocol',
                'servicetype',
                'framedipaddress',
                'callingstationid',
                'acctstarttime',
                'acctsessiontime',
                'acctinputoctets',
                'acctoutputoctets',
            ]);

            foreach ($rows as $row) {
                $serviceType = $this->detectServiceType(
                    $row->framedprotocol,
                    $row->servicetype,
                    $row->nasporttype,
                    $row->nasportid
                );

                $startTime = $row->acctstarttime ? Carbon::parse($row->acctstarttime) : null;
                $elapsedSeconds = (int) ($row->acctsessiontime ?? 0);
                if ($elapsedSeconds <= 0 && $startTime) {
                    $elapsedSeconds = max(0, (int) $startTime->diffInSeconds(now()));
                }

                $nasIp = $row->nasipaddress ?: '-';

                $radacctSessions[] = [
                    'key' => 'radacct-'.$row->radacctid,
                    'radacct_id' => $row->radacctid,
                    'mikrotik_id' => null,
                    'acctsessionid' => $row->acctsessionid,
                    'username' => (string) $row->username,
                    'service_type' => $serviceType,
                    'framed_ip' => $row->framedipaddress ?: '-',
                    'caller_id' => $row->callingstationid ?: '-',
                    'nas_ip' => $nasIp,
                    'nas_name' => $routerNameByHost[$nasIp] ?? $nasIp,
                    'nas_port' => $row->nasportid ?: '-',
                    'started_at' => $startTime?->toIso8601String(),
                    'uptime_seconds' => $elapsedSeconds,
                    'uptime_label' => null,
                    'input_octets' => (int) ($row->acctinputoctets ?? 0),
                    'output_octets' => (int) ($row->acctoutputoctets ?? 0),
                    'source' => 'radacct',
                ];
            }
        } catch (Throwable $e) {
            $radiusStatus['connected'] = false;
            $radiusStatus['error'] = 'Koneksi database FreeRADIUS (`radius`) gagal: '.$e->getMessage();
        }

        // 2. When a specific router is selected, check MikroTik API health only (do NOT pull local MikroTik sessions)
        if ($router) {
            $mikrotikStatus = MikrotikService::fromRouter($router)->testConnection();
            $mikrotikStatus['mode'] = 'single';
        }

        $hotspotCount = count(array_filter($radacctSessions, fn (array $s) => $s['service_type'] === 'hotspot'));
        $pppoeCount = count(array_filter($radacctSessions, fn (array $s) => $s['service_type'] === 'pppoe'));
        $totalTraffic = array_reduce(
            $radacctSessions,
            fn (int $carry, array $s) => $carry + (int) $s['input_octets'] + (int) $s['output_octets'],
            0
        );

        return [
            'sessions' => array_values($radacctSessions),
            'summary' => [
                'total' => count($radacctSessions),
                'hotspot' => $hotspotCount,
                'pppoe' => $pppoeCount,
                'radacct_count' => count($radacctSessions),
                'total_traffic_bytes' => $totalTraffic,
            ],
            'radiusStatus' => $radiusStatus,
            'mikrotikStatus' => $mikrotikStatus,
            'lastSyncedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Router>  $routers
     */
    private function resolveRouter(Request $request, $routers): ?Router
    {
        $requestedId = $request->integer('router_id');

        if ($requestedId > 0) {
            return $routers->firstWhere('id', $requestedId);
        }

        // Default to null => Multi-Router / Semua Router mode (reads all NAS from radacct)
        return null;
    }

    private function detectServiceType(?string $framedProtocol, ?string $serviceType, ?string $nasPortType, ?string $nasPortId): string
    {
        $haystack = strtolower(implode(' ', array_filter([$framedProtocol, $serviceType, $nasPortType, $nasPortId])));

        if (str_contains($haystack, 'ppp') || str_contains($haystack, 'framed-user')) {
            return 'pppoe';
        }

        return 'hotspot';
    }

    /**
     * Broadcast over Reverb safely without failing HTTP requests if Reverb server is stopped.
     *
     * @param  array<string, mixed>  $payload
     */
    private function safeBroadcast(string $action, array $payload): void
    {
        try {
            broadcast(new RadiusSessionUpdated($action, $payload))->toOthers();
        } catch (Throwable $e) {
            Log::debug('Reverb broadcast skipped (fallback polling active): '.$e->getMessage());
        }
    }
}
