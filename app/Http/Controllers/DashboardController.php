<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Radius\Nas;
use App\Models\Radius\Radacct;
use App\Models\Radius\Radcheck;
use App\Models\Router;
use App\Models\ServicePackage;
use App\Services\SystemMetricsService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class DashboardController extends Controller
{
    public function __construct(
        private readonly SystemMetricsService $systemMetrics,
    ) {}

    public function index(): Response
    {
        $routers = Router::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get(['id', 'name', 'host', 'port', 'service_type', 'is_active']);

        $profileCounts = ServicePackage::query()
            ->selectRaw('service_type, COUNT(*) as total')
            ->groupBy('service_type')
            ->pluck('total', 'service_type');

        $hotspotProfiles = (int) ($profileCounts['hotspot'] ?? 0);
        $pppoeProfiles = (int) ($profileCounts['pppoe'] ?? 0);

        // Combine standalone table counts into 1 single SQL round-trip
        $localCounts = DB::selectOne('
            SELECT
                (SELECT COUNT(*) FROM vouchers) AS vouchers_count,
                (SELECT COUNT(*) FROM pppoe_users) AS pppoe_users_count,
                (SELECT COUNT(*) FROM voucher_templates) AS templates_count
        ');

        $stats = [
            'profiles_count' => $hotspotProfiles + $pppoeProfiles,
            'hotspot_profiles_count' => $hotspotProfiles,
            'pppoe_profiles_count' => $pppoeProfiles,
            'vouchers_count' => (int) ($localCounts->vouchers_count ?? 0),
            'pppoe_users_count' => (int) ($localCounts->pppoe_users_count ?? 0),
            'routers_count' => $routers->count(),
            'active_routers_count' => $routers->where('is_active', true)->count(),
            'templates_count' => (int) ($localCounts->templates_count ?? 0),
            'active_sessions_count' => 0,
            'active_hotspot_count' => 0,
            'active_pppoe_count' => 0,
            'radius_users_count' => 0,
            'nas_count' => 0,
            'total_traffic_bytes' => 0,
        ];

        $radiusConnected = true;
        $radiusError = null;
        $recentSessions = [];
        $routerNameByHost = $routers->pluck('name', 'host')->all();

        // Build 14-day daily chart skeleton (Airnow vertical dual-bar chart)
        $dailyMap = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = Carbon::today()->subDays($i);
            $key = $d->format('Y-m-d');
            $dailyMap[$key] = [
                'date' => $key,
                'label' => $d->format('d M'),
                'hotspot' => 0,
                'pppoe' => 0,
            ];
        }

        $radiusSnapshot = Cache::remember('radiusops:dashboard:summary', 15, function () use ($routerNameByHost): array {
            $radiusConnected = true;
            $radiusError = null;
            $activeSessionsCount = 0;
            $activeHotspotCount = 0;
            $activePppoeCount = 0;
            $radiusUsersCount = 0;
            $nasCount = 0;
            $totalTrafficBytes = 0;
            $recentSessions = [];
            $historyRows = [];

            try {
                $activeRows = Radacct::query()
                    ->active()
                    ->orderByDesc('acctstarttime')
                    ->limit(200)
                    ->get([
                        'radacctid',
                        'username',
                        'nasipaddress',
                        'framedipaddress',
                        'callingstationid',
                        'acctstarttime',
                        'acctinputoctets',
                        'acctoutputoctets',
                        'framedprotocol',
                        'servicetype',
                        'nasporttype',
                        'nasportid',
                    ]);

                $activeSessionsCount = $activeRows->count();
                $radiusUsersCount = Radcheck::query()->where('attribute', 'Cleartext-Password')->count();
                $nasCount = Nas::query()->count();

                foreach ($activeRows as $row) {
                    $haystack = strtolower(implode(' ', array_filter([$row->framedprotocol, $row->servicetype, $row->nasporttype, $row->nasportid])));
                    $isPppoe = str_contains($haystack, 'ppp') || str_contains($haystack, 'framed-user');
                    if ($isPppoe) {
                        $activePppoeCount++;
                    } else {
                        $activeHotspotCount++;
                    }
                    $inputOctets = (int) ($row->acctinputoctets ?? 0);
                    $outputOctets = (int) ($row->acctoutputoctets ?? 0);
                    $totalTrafficBytes += $inputOctets + $outputOctets;

                    if (count($recentSessions) < 6) {
                        $nasIp = $row->nasipaddress ?: '-';
                        $recentSessions[] = [
                            'id' => $row->radacctid,
                            'username' => $row->username,
                            'service_type' => $isPppoe ? 'pppoe' : 'hotspot',
                            'framed_ip' => $row->framedipaddress ?: '-',
                            'caller_id' => $row->callingstationid ?: '-',
                            'nas_ip' => $nasIp,
                            'nas_name' => $routerNameByHost[$nasIp] ?? $nasIp,
                            'started_at' => $row->acctstarttime?->toIso8601String(),
                            'input_octets' => $inputOctets,
                            'output_octets' => $outputOctets,
                        ];
                    }
                }

                // Populate 14-day session counts via cached SQL aggregation (60s TTL)
                $since = Carbon::today()->subDays(13)->startOfDay();
                $historyRows = Cache::remember('radiusops:dashboard:daily_chart:'.$since->format('Y-m-d'), 60, function () use ($since) {
                    return Radacct::query()
                        ->selectRaw("
                            DATE(acctstarttime) as day_key,
                            COUNT(*) as total_count,
                            SUM(CASE
                                WHEN LOWER(COALESCE(framedprotocol, '')) LIKE '%ppp%'
                                  OR LOWER(COALESCE(servicetype, '')) LIKE '%ppp%'
                                  OR LOWER(COALESCE(servicetype, '')) LIKE '%framed-user%'
                                  OR LOWER(COALESCE(nasporttype, '')) LIKE '%ppp%'
                                  OR LOWER(COALESCE(nasportid, '')) LIKE '%ppp%'
                                THEN 1 ELSE 0 END) as pppoe_count
                        ")
                        ->whereNotNull('acctstarttime')
                        ->where('acctstarttime', '>=', $since)
                        ->groupByRaw('DATE(acctstarttime)')
                        ->get()
                        ->toArray();
                });
            } catch (Throwable $e) {
                $radiusConnected = false;
                $radiusError = $e->getMessage();
            }

            return [
                'radiusConnected' => $radiusConnected,
                'radiusError' => $radiusError,
                'active_sessions_count' => $activeSessionsCount,
                'active_hotspot_count' => $activeHotspotCount,
                'active_pppoe_count' => $activePppoeCount,
                'radius_users_count' => $radiusUsersCount,
                'nas_count' => $nasCount,
                'total_traffic_bytes' => $totalTrafficBytes,
                'recentSessions' => $recentSessions,
                'historyRows' => $historyRows,
            ];
        });

        $radiusConnected = $radiusSnapshot['radiusConnected'];
        $radiusError = $radiusSnapshot['radiusError'];
        $recentSessions = $radiusSnapshot['recentSessions'];
        $stats['active_sessions_count'] = $radiusSnapshot['active_sessions_count'];
        $stats['active_hotspot_count'] = $radiusSnapshot['active_hotspot_count'];
        $stats['active_pppoe_count'] = $radiusSnapshot['active_pppoe_count'];
        $stats['radius_users_count'] = $radiusSnapshot['radius_users_count'];
        $stats['nas_count'] = $radiusSnapshot['nas_count'];
        $stats['total_traffic_bytes'] = $radiusSnapshot['total_traffic_bytes'];

        foreach ($radiusSnapshot['historyRows'] as $hr) {
            $dayKey = (string) ($hr['day_key'] ?? '');
            if (! isset($dailyMap[$dayKey])) {
                continue;
            }
            $pppoe = (int) ($hr['pppoe_count'] ?? 0);
            $total = (int) ($hr['total_count'] ?? 0);
            $dailyMap[$dayKey]['pppoe'] = $pppoe;
            $dailyMap[$dayKey]['hotspot'] = max(0, $total - $pppoe);
        }

        return Inertia::render('Dashboard', [
            'stats' => $stats,
            'dailyChart' => array_values($dailyMap),
            'radiusConnected' => $radiusConnected,
            'radiusError' => $radiusError,
            'routers' => $routers,
            'recentSessions' => $recentSessions,
            'branding' => AppSetting::branding(),
            'systemMetrics' => $this->systemMetrics->collect(useCache: true),
        ]);
    }

    public function systemMetrics(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'metrics' => $this->systemMetrics->collect(useCache: false),
        ]);
    }
}
