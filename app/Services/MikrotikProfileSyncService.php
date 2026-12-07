<?php

namespace App\Services;

use App\Models\Router;
use App\Models\ServicePackage;
use Illuminate\Support\Facades\Cache;
use RouterOS\Query;
use Throwable;

class MikrotikProfileSyncService
{
    public const HOTSPOT_PREFIX = 'rad-hs-';
    public const PPPOE_PREFIX = 'rad-pppoe-';

    private const CATALOG_CACHE_KEY = 'radiusops:mikrotik:catalog:v1';

    public static function isSystemProfileName(?string $name): bool
    {
        $clean = trim((string) ($name ?? ''));

        return str_starts_with($clean, self::HOTSPOT_PREFIX)
            || str_starts_with($clean, self::PPPOE_PREFIX);
    }

    /**
     * Fetch MikroTik Hotspot Profiles, PPP Profiles, and IP Pools across active routers
     * with short-lived caching (60s) so opening /radius/profiles does not block on every visit.
     *
     * @return array{hotspot_groups: array<int, array<string, mixed>>, ppp_groups: array<int, array<string, mixed>>, ip_pools: array<int, array<string, mixed>>, connected: bool}
     */
    public function getCatalog(bool $forceRefresh = false): array
    {
        $activeRouters = Router::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        if ($activeRouters->isEmpty()) {
            return [
                'hotspot_groups' => [],
                'ppp_groups' => [],
                'ip_pools' => [],
                'connected' => false,
            ];
        }

        $fingerprint = md5($activeRouters->map(fn (Router $r) => implode('|', [
            $r->id,
            $r->host,
            $r->port,
            $r->service_type,
            $r->updated_at?->timestamp,
        ]))->implode(';'));

        $cacheKey = self::CATALOG_CACHE_KEY.':'.$fingerprint;

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addSeconds(300), function () use ($activeRouters, $forceRefresh): array {
            $hotspotGroups = [];
            $pppGroups = [];
            $ipPools = [];
            $seenHs = [];
            $seenPpp = [];
            $seenPools = [];
            $connected = false;

            foreach ($activeRouters as $router) {
                if (! $forceRefresh && $this->isRouterBackedOff($router)) {
                    continue;
                }

                try {
                    $service = MikrotikService::fromRouter($router, maxTimeout: 2);
                    // Connect ONCE up front so an offline router never triggers 3 consecutive TCP timeouts
                    $service->client();
                    $this->clearRouterBackoff($router);

                    try {
                        foreach ($service->getHotspotUserProfiles() as $mp) {
                            $connected = true;
                            $gName = (string) ($mp['name'] ?? '');
                            if ($gName !== '' && ! isset($seenHs[$gName])) {
                                $seenHs[$gName] = true;
                                $hotspotGroups[] = $mp;
                            }
                        }
                    } catch (Throwable) {
                        // Hotspot menu may not be enabled on PPPoE-only routers
                    }

                    try {
                        foreach ($service->getPppProfiles() as $pp) {
                            $connected = true;
                            $pName = (string) ($pp['name'] ?? '');
                            if ($pName !== '' && ! isset($seenPpp[$pName])) {
                                $seenPpp[$pName] = true;
                                $pppGroups[] = $pp;
                            }
                        }
                    } catch (Throwable) {
                        // Non-fatal
                    }

                    try {
                        foreach ($service->getIpPools() as $pool) {
                            $connected = true;
                            $poolName = (string) ($pool['name'] ?? '');
                            if ($poolName !== '' && ! isset($seenPools[$poolName])) {
                                $seenPools[$poolName] = true;
                                $ipPools[] = $pool;
                            }
                        }
                    } catch (Throwable) {
                        // Non-fatal
                    }
                } catch (Throwable) {
                    $this->markRouterDown($router);
                    // Continue checking remaining routers
                }
            }

            return [
                'hotspot_groups' => $hotspotGroups,
                'ppp_groups' => $pppGroups,
                'ip_pools' => $ipPools,
                'connected' => $connected,
            ];
        });
    }

    public function forgetCatalogCache(): void
    {
        $activeRouters = Router::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'host', 'port', 'service_type', 'updated_at']);

        if ($activeRouters->isEmpty()) {
            return;
        }

        $fingerprint = md5($activeRouters->map(fn (Router $r) => implode('|', [
            $r->id,
            $r->host,
            $r->port,
            $r->service_type,
            $r->updated_at?->timestamp,
        ]))->implode(';'));

        Cache::forget(self::CATALOG_CACHE_KEY.':'.$fingerprint);
    }

    /**
     * Check & automatically create missing system-managed profiles (rad-hs-* / rad-pppoe-*)
     * on a newly added or updated MikroTik router according to its service_type.
     *
     * @return array{checked: int, created: int, existing: int, error: ?string}
     */
    public function syncSystemProfilesToRouter(Router $router): array
    {
        if (! $router->is_active) {
            return ['checked' => 0, 'created' => 0, 'existing' => 0, 'error' => null];
        }

        $serviceType = $router->service_type ?: 'both';
        $allowedTypes = match ($serviceType) {
            'hotspot' => ['hotspot'],
            'pppoe' => ['pppoe'],
            default => ['hotspot', 'pppoe'],
        };

        $packages = ServicePackage::query()
            ->where('is_active', true)
            ->whereIn('service_type', $allowedTypes)
            ->whereNotNull('mikrotik_group')
            ->where(function ($q) {
                $q->where('mikrotik_group', 'like', self::HOTSPOT_PREFIX.'%')
                    ->orWhere('mikrotik_group', 'like', self::PPPOE_PREFIX.'%');
            })
            ->orderBy('id')
            ->get();

        if ($packages->isEmpty()) {
            return ['checked' => 0, 'created' => 0, 'existing' => 0, 'error' => null];
        }

        $hsPackages = $packages->filter(
            fn (ServicePackage $p) => ($p->service_type ?: 'hotspot') === 'hotspot'
                && str_starts_with((string) $p->mikrotik_group, self::HOTSPOT_PREFIX)
        )->unique('mikrotik_group')->values();

        $pppPackages = $packages->filter(
            fn (ServicePackage $p) => $p->service_type === 'pppoe'
                && str_starts_with((string) $p->mikrotik_group, self::PPPOE_PREFIX)
        )->unique('mikrotik_group')->values();

        $checked = $hsPackages->count() + $pppPackages->count();
        if ($checked === 0) {
            return ['checked' => 0, 'created' => 0, 'existing' => 0, 'error' => null];
        }

        $created = 0;
        $existing = 0;

        try {
            $mt = $this->makeClientService($router);
            $mt->client();
            $this->clearRouterBackoff($router);

            if ($hsPackages->isNotEmpty()) {
                $existingHsNames = array_fill_keys(
                    array_map(
                        static fn (array $row): string => (string) ($row['name'] ?? ''),
                        $mt->getHotspotUserProfiles()
                    ),
                    true
                );

                foreach ($hsPackages as $pkg) {
                    $groupName = trim((string) $pkg->mikrotik_group);
                    if ($groupName === '') {
                        continue;
                    }

                    if (isset($existingHsNames[$groupName])) {
                        $existing++;
                        continue;
                    }

                    $mt->syncHotspotUserProfile(
                        profileName: $groupName,
                        addMacCookie: (bool) $pkg->add_mac_cookie,
                        macCookieTimeout: $pkg->mac_cookie_timeout,
                    );
                    $existingHsNames[$groupName] = true;
                    $created++;
                }
            }

            if ($pppPackages->isNotEmpty()) {
                $existingPppNames = array_fill_keys(
                    array_map(
                        static fn (array $row): string => (string) ($row['name'] ?? ''),
                        $mt->getPppProfiles()
                    ),
                    true
                );

                foreach ($pppPackages as $pkg) {
                    $groupName = trim((string) $pkg->mikrotik_group);
                    if ($groupName === '') {
                        continue;
                    }

                    if (isset($existingPppNames[$groupName])) {
                        $existing++;
                        continue;
                    }

                    $mt->syncPppProfile(
                        profileName: $groupName,
                        localAddress: $pkg->local_address,
                        remotePool: $pkg->remote_pool,
                        onlyOne: (int) ($pkg->shared_users ?: 1) === 1,
                    );
                    $existingPppNames[$groupName] = true;
                    $created++;
                }
            }

            return [
                'checked' => $checked,
                'created' => $created,
                'existing' => $existing,
                'error' => null,
            ];
        } catch (Throwable $e) {
            $this->markRouterDown($router);

            return [
                'checked' => $checked,
                'created' => $created,
                'existing' => $existing,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Automatically remove all system-managed profiles (rad-hs-* & rad-pppoe-*)
     * from a MikroTik router when the router is deleted from the application.
     * Manual profiles on MikroTik (e.g. default, Radius, Admin) are never touched.
     *
     * @return array{deleted: int, error: ?string}
     */
    public function cleanupSystemProfilesFromRouter(Router $router): array
    {
        $deleted = 0;

        try {
            $mt = $this->makeClientService($router);
            $mt->client();
            $this->clearRouterBackoff($router);
            $client = $mt->client();

            // 1. Remove Hotspot User Profiles prefixed with rad-hs-
            try {
                $hsRows = $client->query(new Query('/ip/hotspot/user/profile/print'))->read();
                if (is_array($hsRows)) {
                    foreach ($hsRows as $row) {
                        $name = trim((string) ($row['name'] ?? ''));
                        if (! empty($row['.id']) && str_starts_with($name, self::HOTSPOT_PREFIX)) {
                            $client->query(
                                (new Query('/ip/hotspot/user/profile/remove'))->equal('.id', $row['.id'])
                            )->read();
                            $deleted++;
                        }
                    }
                }
            } catch (Throwable) {
                // Hotspot menu might be disabled on PPPoE-only routers
            }

            // 2. Remove PPP Profiles prefixed with rad-pppoe-
            try {
                $pppRows = $client->query(new Query('/ppp/profile/print'))->read();
                if (is_array($pppRows)) {
                    foreach ($pppRows as $row) {
                        $name = trim((string) ($row['name'] ?? ''));
                        if (! empty($row['.id']) && str_starts_with($name, self::PPPOE_PREFIX)) {
                            $client->query(
                                (new Query('/ppp/profile/remove'))->equal('.id', $row['.id'])
                            )->read();
                            $deleted++;
                        }
                    }
                }
            } catch (Throwable) {
                // Non-fatal
            }

            return ['deleted' => $deleted, 'error' => null];
        } catch (Throwable $e) {
            return ['deleted' => $deleted, 'error' => $e->getMessage()];
        }
    }

    public function isRouterBackedOff(Router $router): bool
    {
        return Cache::has("radiusops:mt:down:{$router->id}");
    }

    public function markRouterDown(Router $router, int $ttlSeconds = 20): void
    {
        Cache::put("radiusops:mt:down:{$router->id}", true, $ttlSeconds);
    }

    public function clearRouterBackoff(Router $router): void
    {
        Cache::forget("radiusops:mt:down:{$router->id}");
    }

    private function makeClientService(Router $router): MikrotikService
    {
        return MikrotikService::fromRouter($router, maxTimeout: 3);
    }
}
