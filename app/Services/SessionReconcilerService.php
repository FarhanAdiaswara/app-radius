<?php

namespace App\Services;

use App\Models\Radius\Radacct;
use App\Models\Router;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SessionReconcilerService
{
    private const THROTTLE_LOCK_KEY = 'radiusops:sessions:reconcile_lock';

    /**
     * Newly started sessions younger than this grace window (seconds) are never closed
     * during MikroTik comparison to prevent closing a login still completing its handshake.
     */
    private const GRACE_SECONDS = 15;

    public function __construct(
        private readonly MikrotikProfileSyncService $profileSync,
    ) {}

    /**
     * Reconcile open FreeRADIUS `radacct` sessions against live MikroTik active sessions
     * and close duplicate same-device roaming sessions automatically.
     *
     * @return array{checked_routers: int, closed_stale: int, closed_duplicates: int, skipped: bool}
     */
    public function reconcile(?Router $onlyRouter = null, bool $force = false, int $throttleSeconds = 10): array
    {
        if (app()->runningUnitTests() && ! $force) {
            return ['checked_routers' => 0, 'closed_stale' => 0, 'closed_duplicates' => 0, 'skipped' => true];
        }

        if (! $force && $throttleSeconds > 0) {
            $lockKey = $onlyRouter ? self::THROTTLE_LOCK_KEY.':'.$onlyRouter->id : self::THROTTLE_LOCK_KEY;
            if (! Cache::add($lockKey, true, $throttleSeconds)) {
                return ['checked_routers' => 0, 'closed_stale' => 0, 'closed_duplicates' => 0, 'skipped' => true];
            }
        }

        try {
            $radQuery = Radacct::query()
                ->active()
                ->orderByDesc('radacctid')
                ->limit(500);

            if ($onlyRouter) {
                $radQuery->where('nasipaddress', $onlyRouter->host);
            }

            $openRows = $radQuery->get([
                'radacctid',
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
            ]);
        } catch (Throwable) {
            return ['checked_routers' => 0, 'closed_stale' => 0, 'closed_duplicates' => 0, 'skipped' => false];
        }

        if ($openRows->isEmpty()) {
            return ['checked_routers' => 0, 'closed_stale' => 0, 'closed_duplicates' => 0, 'skipped' => false];
        }

        // 1. Close older duplicate open sessions from the SAME device (same username + same MAC)
        //    e.g., phone switched Wi-Fi between APs/routers or re-logged without Accounting-Stop arriving.
        $closedDuplicates = $this->closeDuplicateSameDeviceSessions($openRows);

        if ($closedDuplicates > 0) {
            $openRows = $openRows->filter(fn ($row) => empty($row->_reconciled_closed))->values();
        }

        // 2. Compare remaining open radacct rows per NAS against MikroTik live active sessions
        $routersByHost = ($onlyRouter ? collect([$onlyRouter]) : Router::query()->where('is_active', true)->get())
            ->keyBy(static fn (Router $r): string => trim((string) $r->host));

        $rowsByNas = $openRows->groupBy(static fn ($row): string => trim((string) ($row->nasipaddress ?? '')));
        $checkedRouters = 0;
        $closedStale = 0;

        foreach ($rowsByNas as $nasIp => $nasRows) {
            if ($nasIp === '' || ! $routersByHost->has($nasIp)) {
                continue;
            }

            /** @var Router $router */
            $router = $routersByHost->get($nasIp);
            if (! $force && $this->profileSync->isRouterBackedOff($router)) {
                continue;
            }

            $liveSessions = $this->fetchLiveMikrotikSessions($router);
            if ($liveSessions === null) {
                $this->profileSync->markRouterDown($router);
                continue;
            }

            $this->profileSync->clearRouterBackoff($router);
            $checkedRouters++;

            $closedStale += $this->closeMissingFromMikrotik($nasRows, $liveSessions);
        }

        if ($closedDuplicates > 0 || $closedStale > 0) {
            Cache::forget('radiusops:dashboard:summary');
        }

        return [
            'checked_routers' => $checkedRouters,
            'closed_stale' => $closedStale,
            'closed_duplicates' => $closedDuplicates,
            'skipped' => false,
        ];
    }

    /**
     * Close older open radacct rows when the exact same user + MAC has a newer active session.
     *
     * @param  Collection<int, Radacct>  $openRows  Ordered newest-first by radacctid
     */
    public function closeDuplicateSameDeviceSessions(Collection $openRows): int
    {
        $seen = [];
        $toClose = [];

        foreach ($openRows as $row) {
            $user = strtolower(trim((string) ($row->username ?? '')));
            $mac = $this->normalizeMac($row->callingstationid);
            if ($user === '' || $mac === '') {
                continue;
            }

            $deviceKey = $user.'|'.$mac;
            if (isset($seen[$deviceKey])) {
                $toClose[] = $row;
                $row->_reconciled_closed = true;
            } else {
                $seen[$deviceKey] = true;
            }
        }

        return $this->closeRadacctRows($toClose, 'User-Request');
    }

    /**
     * Close open radacct rows for a reachable router that are no longer present in MikroTik live sessions.
     *
     * @param  Collection<int, Radacct>  $nasRows
     * @param  array{hotspot: array<int, array<string, mixed>>|null, pppoe: array<int, array<string, mixed>>|null}  $liveSessions
     */
    public function closeMissingFromMikrotik(Collection $nasRows, array $liveSessions): int
    {
        $hotspotLive = $liveSessions['hotspot'];
        $pppoeLive = $liveSessions['pppoe'];

        $toClose = [];
        $now = now();

        foreach ($nasRows as $row) {
            $startTime = $row->acctstarttime ? Carbon::parse($row->acctstarttime) : null;
            if ($startTime && $startTime->diffInSeconds($now, false) < self::GRACE_SECONDS) {
                continue;
            }

            $serviceType = $this->detectServiceType(
                $row->framedprotocol,
                $row->servicetype,
                $row->nasporttype,
                $row->nasportid
            );

            $liveList = $serviceType === 'pppoe' ? $pppoeLive : $hotspotLive;

            // If we failed to read that specific MikroTik menu (e.g. hotspot package disabled), do not falsely close
            if ($liveList === null) {
                continue;
            }

            if (! $this->matchesLiveSession($row, $liveList)) {
                $toClose[] = $row;
            }
        }

        return $this->closeRadacctRows($toClose, 'Lost-Carrier');
    }

    /**
     * @param  array<int, array<string, mixed>>  $liveList
     */
    private function matchesLiveSession(Radacct $row, array $liveList): bool
    {
        $radUser = strtolower(trim((string) ($row->username ?? '')));
        if ($radUser === '') {
            return true;
        }

        $radMac = $this->normalizeMac($row->callingstationid);
        $radIp = trim((string) ($row->framedipaddress ?? ''));

        foreach ($liveList as $live) {
            $liveUser = strtolower(trim((string) ($live['username'] ?? '')));
            if ($liveUser !== $radUser) {
                continue;
            }

            // If both have MAC/caller-id, verify same device (handles shared_users > 1 accurately)
            $liveMac = $this->normalizeMac($live['caller_id'] ?? null);
            if ($radMac !== '' && $liveMac !== '') {
                if ($radMac === $liveMac) {
                    return true;
                }
                continue;
            }

            // Otherwise match by IP if both present, or username alone
            $liveIp = trim((string) ($live['address'] ?? ''));
            if ($radIp !== '' && $liveIp !== '') {
                if ($radIp === $liveIp) {
                    return true;
                }
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Fetch live active Hotspot and PPPoE sessions from a single MikroTik router.
     * Returns null if the router API cannot be reached.
     *
     * @return array{hotspot: array<int, array<string, mixed>>|null, pppoe: array<int, array<string, mixed>>|null}|null
     */
    protected function fetchLiveMikrotikSessions(Router $router): ?array
    {
        try {
            $mt = MikrotikService::fromRouter($router, maxTimeout: 2);
            $mt->client();
        } catch (Throwable) {
            return null;
        }

        $serviceType = $router->service_type ?: 'both';
        $hotspot = null;
        $pppoe = null;

        if (in_array($serviceType, ['hotspot', 'both'], true)) {
            try {
                $hotspot = $mt->getActiveHotspot();
            } catch (Throwable) {
                $hotspot = null;
            }
        }

        if (in_array($serviceType, ['pppoe', 'both'], true)) {
            try {
                $pppoe = $mt->getActivePpp();
            } catch (Throwable) {
                $pppoe = null;
            }
        }

        return [
            'hotspot' => $hotspot,
            'pppoe' => $pppoe,
        ];
    }

    /**
     * @param  array<int, Radacct>  $rows
     */
    private function closeRadacctRows(array $rows, string $terminateCause): int
    {
        if (empty($rows)) {
            return 0;
        }

        $closed = 0;
        $now = now();

        foreach ($rows as $row) {
            try {
                $startTime = $row->acctstarttime ? Carbon::parse($row->acctstarttime) : null;
                $elapsed = (int) ($row->acctsessiontime ?? 0);
                if ($elapsed <= 0 && $startTime) {
                    $elapsed = max(0, (int) $startTime->diffInSeconds($now));
                }

                $updated = Radacct::query()
                    ->where('radacctid', $row->radacctid)
                    ->whereNull('acctstoptime')
                    ->update([
                        'acctstoptime' => $now,
                        'acctsessiontime' => $elapsed,
                        'acctterminatecause' => $terminateCause,
                    ]);

                if ($updated > 0) {
                    $closed++;
                }
            } catch (Throwable) {
                // Non-fatal per row
            }
        }

        return $closed;
    }

    private function normalizeMac(?string $value): string
    {
        $clean = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', (string) ($value ?? '')) ?: '');

        return strlen($clean) === 12 ? $clean : '';
    }

    private function detectServiceType(?string $framedProtocol, ?string $serviceType, ?string $nasPortType, ?string $nasPortId): string
    {
        $haystack = strtolower(implode(' ', array_filter([$framedProtocol, $serviceType, $nasPortType, $nasPortId])));

        if (str_contains($haystack, 'ppp') || str_contains($haystack, 'framed-user')) {
            return 'pppoe';
        }

        return 'hotspot';
    }
}
