<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\PppoeUser;
use App\Models\Radius\Radgroupcheck;
use App\Models\Radius\Radgroupreply;
use App\Models\Radius\Radusergroup;
use App\Models\Router;
use App\Models\ServicePackage;
use App\Models\Voucher;
use App\Services\MikrotikProfileSyncService;
use App\Services\MikrotikService;
use App\Services\RadiusStatusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ProfileController extends Controller
{
    public function __construct(
        private readonly MikrotikProfileSyncService $profileSync,
    ) {}

    public function index(Request $request): Response
    {
        $profiles = ServicePackage::query()
            ->orderByDesc('id')
            ->get();

        // Check FreeRADIUS database status, existing synced group names & usage counts (no N+1)
        $radiusConnected = true;
        $radiusError = null;
        $syncedGroups = [];
        $radUsergroupCounts = [];

        try {
            $replyGroups = Radgroupreply::query()->distinct()->pluck('groupname')->all();
            $checkGroups = Radgroupcheck::query()->distinct()->pluck('groupname')->all();
            $syncedGroups = array_values(array_unique(array_merge($replyGroups, $checkGroups)));
            $radUsergroupCounts = Radusergroup::query()
                ->selectRaw('groupname, COUNT(DISTINCT username) as cnt')
                ->groupBy('groupname')
                ->pluck('cnt', 'groupname')
                ->all();
        } catch (Throwable $e) {
            $radiusConnected = false;
            $radiusError = $e->getMessage();
        }

        $voucherCounts = Voucher::query()
            ->selectRaw('profile, COUNT(*) as cnt')
            ->groupBy('profile')
            ->pluck('cnt', 'profile')
            ->all();

        $pppoeCounts = PppoeUser::query()
            ->selectRaw('profile, COUNT(*) as cnt')
            ->groupBy('profile')
            ->pluck('cnt', 'profile')
            ->all();

        // Cached MikroTik catalog (60s TTL, auto-invalidated on router/profile changes)
        $catalog = $this->profileSync->getCatalog($request->boolean('refresh_mikrotik'));

        return Inertia::render('Radius/Profiles', [
            'profiles' => $profiles->map(function (ServicePackage $p) use ($syncedGroups, $voucherCounts, $pppoeCounts, $radUsergroupCounts) {
                $localCount = (int) ($voucherCounts[$p->name] ?? 0) + (int) ($pppoeCounts[$p->name] ?? 0);
                $radCount = (int) ($radUsergroupCounts[$p->name] ?? 0);

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'code' => $p->code,
                    'service_type' => $p->service_type ?: 'hotspot',
                    'mikrotik_group' => $p->mikrotik_group,
                    'local_address' => $p->local_address,
                    'remote_pool' => $p->remote_pool,
                    'rate_limit' => $p->rate_limit,
                    'validity' => $p->validity,
                    'expire_mode' => in_array($p->expire_mode, ['unlimited', 'none'], true) ? 'unlimited' : 'rem',
                    'shared_users' => (int) ($p->shared_users ?: 1),
                    'add_mac_cookie' => (bool) $p->add_mac_cookie,
                    'mac_cookie_timeout' => $p->mac_cookie_timeout,
                    'price' => (float) $p->price,
                    'selling_price' => (float) $p->selling_price,
                    'description' => $p->description,
                    'is_active' => (bool) $p->is_active,
                    'synced_to_radius' => in_array($p->name, $syncedGroups, true),
                    'users_count' => max($localCount, $radCount),
                ];
            })->values(),
            'mikrotikGroups' => $catalog['hotspot_groups'],
            'mikrotikPppGroups' => $catalog['ppp_groups'],
            'mikrotikIpPools' => $catalog['ip_pools'],
            'mikrotikConnected' => $catalog['connected'],
            'radiusConnected' => $radiusConnected,
            'radiusError' => $radiusError,
            'branding' => AppSetting::branding(),
            'initialTab' => $request->query('type') === 'pppoe' ? 'pppoe' : 'hotspot',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateProfile($request);
        $groupName = $this->normalizeProfileName($validated['name']);
        $serviceType = $validated['service_type'] ?? 'hotspot';

        if (ServicePackage::query()->where('name', $groupName)->exists()) {
            return redirect()
                ->back()
                ->withErrors(['name' => "Profil \"{$groupName}\" sudah ada. Gunakan nama lain atau edit profil yang sudah ada."]);
        }

        $code = Str::upper(Str::slug($groupName, '-'));
        if (ServicePackage::query()->where('code', $code)->exists()) {
            $code .= '-'.Str::upper(Str::random(3));
        }

        $isPppoe = $serviceType === 'pppoe';
        $isUnlimited = $isPppoe || in_array($validated['expire_mode'] ?? 'rem', ['unlimited', 'none'], true);
        $addMacCookie = ! $isPppoe && (bool) ($validated['add_mac_cookie'] ?? false);
        $macCookieTimeout = $addMacCookie
            ? (trim((string) ($validated['mac_cookie_timeout'] ?? '')) ?: '3d 00:00:00')
            : null;
        $autoCreateGroup = (bool) ($validated['auto_create_mikrotik_group'] ?? false);
        $mikrotikGroup = trim((string) ($validated['mikrotik_group'] ?? ''));

        if ($mikrotikGroup !== '' && $autoCreateGroup) {
            $mikrotikGroup = $this->normalizeProfileName($mikrotikGroup);
        }

        $needsAutoSystemGroupName = ($autoCreateGroup || $addMacCookie) && $mikrotikGroup === '';

        $profile = ServicePackage::create([
            'name' => $groupName,
            'code' => $code,
            'service_type' => $serviceType,
            'mikrotik_group' => $mikrotikGroup !== '' ? $mikrotikGroup : null,
            'local_address' => $isPppoe ? (trim((string) ($validated['local_address'] ?? '')) ?: null) : null,
            'remote_pool' => $isPppoe ? (trim((string) ($validated['remote_pool'] ?? '')) ?: null) : null,
            'rate_limit' => $this->normalizeRateLimit($validated['rate_limit'] ?? null),
            'validity' => $isUnlimited ? null : (trim((string) ($validated['validity'] ?? '')) ?: null),
            'expire_mode' => $isUnlimited ? 'unlimited' : 'rem',
            'shared_users' => max(1, (int) ($validated['shared_users'] ?? 1)),
            'add_mac_cookie' => $addMacCookie,
            'mac_cookie_timeout' => $macCookieTimeout,
            'price' => (float) ($validated['price'] ?? 0),
            'selling_price' => (float) ($validated['selling_price'] ?? $validated['price'] ?? 0),
            'description' => ($validated['description'] ?? null) ?: null,
            'is_active' => true,
        ]);

        if ($needsAutoSystemGroupName) {
            $generatedGroup = $this->buildSystemMikrotikGroupName($serviceType, $profile->id, $groupName);
            $profile->update(['mikrotik_group' => $generatedGroup]);
            $profile = $profile->fresh();
        }

        return $this->finalizeProfileSync(
            profile: $profile,
            verb: 'ditambahkan',
            syncMikrotikCookie: ! $isPppoe && (bool) ($validated['sync_mikrotik_cookie'] ?? $addMacCookie),
            autoCreateMikrotikGroup: $autoCreateGroup,
        );
    }

    public function update(Request $request, ServicePackage $profile): RedirectResponse
    {
        $validated = $this->validateProfile($request);
        $oldName = $profile->name;
        $newName = $this->normalizeProfileName($validated['name']);
        $serviceType = $validated['service_type'] ?? $profile->service_type ?? 'hotspot';

        if ($newName !== $oldName && ServicePackage::query()->where('name', $newName)->where('id', '!=', $profile->id)->exists()) {
            return redirect()
                ->back()
                ->withErrors(['name' => "Profil \"{$newName}\" sudah digunakan."]);
        }

        $isPppoe = $serviceType === 'pppoe';
        $isUnlimited = $isPppoe || in_array($validated['expire_mode'] ?? 'rem', ['unlimited', 'none'], true);
        $addMacCookie = ! $isPppoe && (bool) ($validated['add_mac_cookie'] ?? false);
        $macCookieTimeout = $addMacCookie
            ? (trim((string) ($validated['mac_cookie_timeout'] ?? '')) ?: '3d 00:00:00')
            : null;
        $autoCreateGroup = (bool) ($validated['auto_create_mikrotik_group'] ?? false);
        $mikrotikGroup = trim((string) ($validated['mikrotik_group'] ?? ''));

        if ($mikrotikGroup !== '' && $autoCreateGroup) {
            $mikrotikGroup = $this->normalizeProfileName($mikrotikGroup);
        }

        if (($autoCreateGroup || $addMacCookie) && $mikrotikGroup === '') {
            $mikrotikGroup = $this->buildSystemMikrotikGroupName($serviceType, $profile->id, $newName);
        }

        $profile->update([
            'name' => $newName,
            'service_type' => $serviceType,
            'mikrotik_group' => $mikrotikGroup !== '' ? $mikrotikGroup : null,
            'local_address' => $isPppoe ? (trim((string) ($validated['local_address'] ?? '')) ?: null) : null,
            'remote_pool' => $isPppoe ? (trim((string) ($validated['remote_pool'] ?? '')) ?: null) : null,
            'rate_limit' => $this->normalizeRateLimit($validated['rate_limit'] ?? null),
            'validity' => $isUnlimited ? null : (trim((string) ($validated['validity'] ?? '')) ?: null),
            'expire_mode' => $isUnlimited ? 'unlimited' : 'rem',
            'shared_users' => max(1, (int) ($validated['shared_users'] ?? 1)),
            'add_mac_cookie' => $addMacCookie,
            'mac_cookie_timeout' => $macCookieTimeout,
            'price' => (float) ($validated['price'] ?? 0),
            'selling_price' => (float) ($validated['selling_price'] ?? $validated['price'] ?? 0),
            'description' => ($validated['description'] ?? null) ?: null,
        ]);

        if ($oldName !== $newName) {
            try {
                Radgroupreply::query()->where('groupname', $oldName)->delete();
                Radgroupcheck::query()->where('groupname', $oldName)->delete();
            } catch (Throwable) {
                // Handled below
            }
        }

        return $this->finalizeProfileSync(
            profile: $profile->fresh(),
            verb: 'diperbarui',
            syncMikrotikCookie: ! $isPppoe && (bool) ($validated['sync_mikrotik_cookie'] ?? $addMacCookie),
            autoCreateMikrotikGroup: $autoCreateGroup,
        );
    }

    public function destroy(ServicePackage $profile): RedirectResponse
    {
        $name = $profile->name;
        $type = $profile->service_type ?: 'hotspot';
        $mikrotikGroup = trim((string) ($profile->mikrotik_group ?? ''));

        // Prevent deletion if profile is still used by any Hotspot voucher, PPPoE user, or FreeRADIUS radusergroup
        $voucherCount = Voucher::query()->where('profile', $name)->count();
        $pppoeCount = PppoeUser::query()->where('profile', $name)->count();
        $radGroupCount = 0;

        try {
            $radGroupCount = Radusergroup::query()
                ->where('groupname', $name)
                ->distinct('username')
                ->count('username');
        } catch (Throwable) {
            // Non-fatal if RADIUS DB is offline; local counts still enforced
        }

        if ($voucherCount > 0 || $pppoeCount > 0 || $radGroupCount > 0) {
            $parts = [];
            if ($voucherCount > 0) {
                $parts[] = "{$voucherCount} voucher Hotspot";
            }
            if ($pppoeCount > 0) {
                $parts[] = "{$pppoeCount} user PPPoE";
            }
            if ($radGroupCount > 0 && empty($parts)) {
                $parts[] = "{$radGroupCount} user di FreeRADIUS";
            } elseif ($radGroupCount > ($voucherCount + $pppoeCount)) {
                $extra = $radGroupCount - ($voucherCount + $pppoeCount);
                $parts[] = "{$extra} user lain di FreeRADIUS";
            }

            return redirect()
                ->route('radius.profiles', ['type' => $type])
                ->with('error', "Profil \"{$name}\" tidak dapat dihapus karena masih digunakan oleh ".implode(' & ', $parts).'. Hapus atau pindahkan user ke profil lain terlebih dahulu.');
        }

        try {
            Radgroupreply::query()->where('groupname', $name)->delete();
            Radgroupcheck::query()->where('groupname', $name)->delete();
        } catch (Throwable) {
            // Non-fatal if RADIUS DB is offline
        }

        $profile->delete();

        $mtNote = '';
        $mtWarning = '';

        if ($mikrotikGroup !== '' && ! in_array(strtolower($mikrotikGroup), ['default', 'default-encryption'], true)) {
            $stillUsedByAnother = ServicePackage::query()
                ->where('service_type', $type)
                ->where('mikrotik_group', $mikrotikGroup)
                ->exists();

            if ($stillUsedByAnother) {
                $mtNote = " (grup MikroTik \"{$mikrotikGroup}\" dipertahankan karena masih dipakai profil lain)";
            } else {
                $summary = $this->deleteMikrotikProfileFromRouters($type, $mikrotikGroup);
                $label = $type === 'pppoe' ? 'PPP Profile' : 'Hotspot User Profile';

                if ($summary['deleted'] > 0) {
                    $this->profileSync->forgetCatalogCache();
                    $mtNote = " & {$label} \"{$mikrotikGroup}\" dihapus dari {$summary['deleted']}/{$summary['total']} router MikroTik";
                }
                if ($summary['failed'] > 0) {
                    $mtWarning = "{$summary['failed']} router MikroTik gagal menghapus {$label} \"{$mikrotikGroup}\"";
                }
            }
        }

        $redirect = redirect()->route('radius.profiles', ['type' => $type]);

        if ($mtWarning !== '') {
            return $redirect->with('warning', "Profil RADIUS \"{$name}\" berhasil dihapus{$mtNote}, namun: {$mtWarning}.");
        }

        return $redirect->with('success', "Profil RADIUS \"{$name}\" berhasil dihapus{$mtNote}.");
    }

    public function syncAll(): RedirectResponse
    {
        $profiles = ServicePackage::query()->where('is_active', true)->get();
        if ($profiles->isEmpty()) {
            return redirect()
                ->route('radius.profiles')
                ->with('success', '0 profil aktif untuk disinkronkan.');
        }

        $err = $this->syncProfilesBatchToRadius($profiles);
        if ($err) {
            return redirect()
                ->route('radius.profiles')
                ->with('error', "Gagal sinkronisasi ke database FreeRADIUS: {$err}");
        }

        return redirect()
            ->route('radius.profiles')
            ->with('success', "{$profiles->count()} profil berhasil disinkronkan ke tabel radgroupcheck & radgroupreply.");
    }

    /**
     * @return array<string, mixed>
     */
    private function validateProfile(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'service_type' => ['nullable', 'in:hotspot,pppoe'],
            'mikrotik_group' => ['nullable', 'string', 'max:100'],
            'auto_create_mikrotik_group' => ['boolean'],
            'local_address' => ['nullable', 'string', 'max:64'],
            'remote_pool' => ['nullable', 'string', 'max:64'],
            'rate_limit' => ['nullable', 'string', 'max:160'],
            'validity' => ['nullable', 'string', 'max:32'],
            'expire_mode' => ['nullable', 'in:rem,unlimited,none'],
            'shared_users' => ['required', 'integer', 'min:1', 'max:100'],
            'add_mac_cookie' => ['boolean'],
            'mac_cookie_timeout' => ['nullable', 'string', 'max:32'],
            'sync_mikrotik_cookie' => ['boolean'],
            'price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);
    }

    private function normalizeProfileName(string $name): string
    {
        return (string) preg_replace('/\s+/', '-', trim($name));
    }

    private function buildSystemMikrotikGroupName(string $serviceType, int $profileId, string $profileName): string
    {
        $prefix = $serviceType === 'pppoe' ? 'rad-pppoe' : 'rad-hs';
        $cleanName = $this->normalizeProfileName($profileName);
        $base = "{$prefix}-{$profileId}-{$cleanName}";

        return substr($base, 0, 64);
    }

    private function normalizeRateLimit(?string $rateLimit): ?string
    {
        if ($rateLimit === null) {
            return null;
        }
        $clean = trim((string) preg_replace('/\s+/', ' ', $rateLimit));

        return $clean !== '' ? $clean : null;
    }

    private function finalizeProfileSync(
        ServicePackage $profile,
        string $verb,
        bool $syncMikrotikCookie,
        bool $autoCreateMikrotikGroup = false,
    ): RedirectResponse {
        $warnings = [];
        $notes = [];
        $isPppoe = $profile->service_type === 'pppoe';

        $radiusErr = $this->syncProfileToRadius($profile);
        if ($radiusErr) {
            $warnings[] = 'sinkronisasi FreeRADIUS gagal ('.$radiusErr.')';
        } else {
            $notes[] = 'tersinkron ke FreeRADIUS';
        }

        if ($autoCreateMikrotikGroup && ! empty($profile->mikrotik_group)) {
            $mtSummary = $isPppoe
                ? $this->syncPppProfileToRouters($profile)
                : $this->syncHotspotProfileToRouters($profile);

            $label = $isPppoe ? 'PPP Profile' : 'Hotspot User Profile';

            if ($mtSummary['total'] === 0) {
                $warnings[] = 'belum ada router MikroTik aktif untuk layanan '.($isPppoe ? 'PPPoE' : 'Hotspot');
            } else {
                if ($mtSummary['synced'] > 0) {
                    $this->profileSync->forgetCatalogCache();
                    $notes[] = "{$label} \"{$profile->mikrotik_group}\" otomatis dibuat/disinkronkan ke {$mtSummary['synced']}/{$mtSummary['total']} router MikroTik";
                }
                if ($mtSummary['failed'] > 0) {
                    $errDetail = ! empty($mtSummary['errors']) ? ' ('.implode('; ', $mtSummary['errors']).')' : '';
                    $warnings[] = "{$mtSummary['failed']} router MikroTik gagal membuat {$label}{$errDetail}";
                }
            }
        } elseif ($syncMikrotikCookie && ! empty($profile->mikrotik_group)) {
            $mtSummary = $this->syncHotspotProfileToRouters($profile);
            if ($mtSummary['total'] > 0) {
                if ($mtSummary['synced'] > 0) {
                    $notes[] = "MAC Cookie tersinkron ke {$mtSummary['synced']}/{$mtSummary['total']} router MikroTik";
                }
                if ($mtSummary['failed'] > 0) {
                    $warnings[] = "{$mtSummary['failed']} router MikroTik gagal disinkronkan MAC Cookie";
                }
            }
        }

        $redirect = redirect()->route('radius.profiles', ['type' => $profile->service_type ?: 'hotspot']);

        if (! empty($warnings)) {
            return $redirect->with('warning', "Profil \"{$profile->name}\" berhasil {$verb}, namun: ".implode('; ', $warnings));
        }

        $suffix = ! empty($notes) ? ' & '.implode(' + ', $notes) : '';

        return $redirect->with('success', "Profil RADIUS \"{$profile->name}\" berhasil {$verb}{$suffix}.");
    }

    /**
     * @return array{total: int, synced: int, failed: int, errors: array<int, string>}
     */
    private function syncHotspotProfileToRouters(ServicePackage $profile): array
    {
        $routers = Router::query()
            ->where('is_active', true)
            ->whereIn('service_type', ['hotspot', 'both'])
            ->orderBy('id')
            ->get();

        $synced = 0;
        $failed = 0;
        $errors = [];

        foreach ($routers as $router) {
            try {
                $service = MikrotikService::fromRouter($router, maxTimeout: 3);

                $service->syncHotspotUserProfile(
                    profileName: (string) $profile->mikrotik_group,
                    addMacCookie: (bool) $profile->add_mac_cookie,
                    macCookieTimeout: $profile->mac_cookie_timeout,
                );
                $synced++;
            } catch (Throwable $e) {
                $failed++;
                $errors[] = "{$router->name}: {$e->getMessage()}";
            }
        }

        return [
            'total' => $routers->count(),
            'synced' => $synced,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    /**
     * @return array{total: int, synced: int, failed: int, errors: array<int, string>}
     */
    private function syncPppProfileToRouters(ServicePackage $profile): array
    {
        $routers = Router::query()
            ->where('is_active', true)
            ->whereIn('service_type', ['pppoe', 'both'])
            ->orderBy('id')
            ->get();

        $synced = 0;
        $failed = 0;
        $errors = [];

        foreach ($routers as $router) {
            try {
                $service = MikrotikService::fromRouter($router, maxTimeout: 3);

                $service->syncPppProfile(
                    profileName: (string) $profile->mikrotik_group,
                    localAddress: $profile->local_address,
                    remotePool: $profile->remote_pool,
                    onlyOne: (int) ($profile->shared_users ?: 1) === 1,
                );
                $synced++;
            } catch (Throwable $e) {
                $failed++;
                $errors[] = "{$router->name}: {$e->getMessage()}";
            }
        }

        return [
            'total' => $routers->count(),
            'synced' => $synced,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    /**
     * @return array{total: int, deleted: int, failed: int}
     */
    private function deleteMikrotikProfileFromRouters(string $serviceType, string $mikrotikGroup): array
    {
        $isPppoe = $serviceType === 'pppoe';
        $allowedTypes = $isPppoe ? ['pppoe', 'both'] : ['hotspot', 'both'];

        $routers = Router::query()
            ->where('is_active', true)
            ->whereIn('service_type', $allowedTypes)
            ->orderBy('id')
            ->get();

        $deleted = 0;
        $failed = 0;

        foreach ($routers as $router) {
            try {
                $service = MikrotikService::fromRouter($router, maxTimeout: 3);

                $res = $isPppoe
                    ? $service->deletePppProfile($mikrotikGroup)
                    : $service->deleteHotspotUserProfile($mikrotikGroup);

                if (! empty($res['deleted'])) {
                    $deleted++;
                }
            } catch (Throwable) {
                $failed++;
            }
        }

        return [
            'total' => $routers->count(),
            'deleted' => $deleted,
            'failed' => $failed,
        ];
    }

    /**
     * Bulk sync multiple RADIUS profiles to radgroupcheck & radgroupreply without N+1 queries.
     *
     * @param  iterable<int, ServicePackage>  $profiles
     */
    private function syncProfilesBatchToRadius(iterable $profiles): ?string
    {
        try {
            $groupNames = [];
            $checkRows = [];
            $replyRows = [];

            foreach ($profiles as $profile) {
                $gname = $profile->name;
                $isPppoe = $profile->service_type === 'pppoe';
                $groupNames[] = $gname;

                $checkRows[] = [
                    'groupname' => $gname,
                    'attribute' => 'Simultaneous-Use',
                    'op' => ':=',
                    'value' => (string) max(1, (int) $profile->shared_users),
                ];

                if ($isPppoe) {
                    $replyRows[] = [
                        'groupname' => $gname,
                        'attribute' => 'Service-Type',
                        'op' => ':=',
                        'value' => 'Framed-User',
                    ];
                    $replyRows[] = [
                        'groupname' => $gname,
                        'attribute' => 'Framed-Protocol',
                        'op' => ':=',
                        'value' => 'PPP',
                    ];

                    if (! empty($profile->remote_pool)) {
                        $replyRows[] = [
                            'groupname' => $gname,
                            'attribute' => 'Framed-Pool',
                            'op' => ':=',
                            'value' => trim((string) $profile->remote_pool),
                        ];
                    }
                }

                if (! empty($profile->mikrotik_group)) {
                    $replyRows[] = [
                        'groupname' => $gname,
                        'attribute' => 'Mikrotik-Group',
                        'op' => ':=',
                        'value' => trim((string) $profile->mikrotik_group),
                    ];
                }

                if (! empty($profile->rate_limit)) {
                    $replyRows[] = [
                        'groupname' => $gname,
                        'attribute' => 'Mikrotik-Rate-Limit',
                        'op' => ':=',
                        'value' => trim((string) $profile->rate_limit),
                    ];
                }

                if (! $isPppoe && ! in_array($profile->expire_mode, ['unlimited', 'none'], true)) {
                    $seconds = RadiusStatusService::validityToSeconds($profile->validity);
                    if ($seconds > 0) {
                        $replyRows[] = [
                            'groupname' => $gname,
                            'attribute' => 'Session-Timeout',
                            'op' => ':=',
                            'value' => (string) $seconds,
                        ];
                    }
                }

                $replyRows[] = [
                    'groupname' => $gname,
                    'attribute' => 'Acct-Interim-Interval',
                    'op' => ':=',
                    'value' => '60',
                ];
            }

            if (empty($groupNames)) {
                return null;
            }

            foreach (array_chunk($groupNames, 500) as $gChunk) {
                Radgroupreply::query()->whereIn('groupname', $gChunk)->delete();
                Radgroupcheck::query()->whereIn('groupname', $gChunk)->delete();
            }

            foreach (array_chunk($checkRows, 500) as $chunk) {
                Radgroupcheck::insert($chunk);
            }

            foreach (array_chunk($replyRows, 500) as $chunk) {
                Radgroupreply::insert($chunk);
            }

            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    private function syncProfileToRadius(ServicePackage $profile): ?string
    {
        return $this->syncProfilesBatchToRadius([$profile]);
    }
}
