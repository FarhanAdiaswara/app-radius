<?php

namespace App\Services;

use App\Models\Radius\Radacct;
use App\Models\Radius\Radcheck;
use App\Models\Radius\Radpostauth;
use App\Models\Radius\Radreply;
use App\Models\Radius\Radusergroup;
use App\Models\Router;
use App\Models\ServicePackage;
use App\Models\Voucher;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class VoucherExpirationService
{
    /**
     * Resolve the FreeRADIUS / MariaDB database clock (`NOW()`) and its offset relative to PHP's APP_TIMEZONE.
     *
     * FreeRADIUS writes `radacct.acctstarttime`, `radpostauth.authdate`, and evaluates `radcheck.Expiration`
     * in the OS/MariaDB local timezone (often UTC on fresh VPS), while Laravel may display in Asia/Jakarta.
     * Aligning against `SELECT NOW()` prevents 7-hour timezone drift in both expiration stamping and UI display.
     *
     * @return array{radius_now: Carbon, to_app_seconds: int}
     */
    public function getRadiusClockContext(): array
    {
        $appNow = Carbon::now();

        try {
            $driver = DB::connection('radius')->getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = DB::connection('radius')->selectOne('SELECT NOW() AS db_now');
                if ($row && ! empty($row->db_now)) {
                    $radiusNow = Carbon::parse((string) $row->db_now);
                    $rawDiff = (int) round($radiusNow->diffInSeconds($appNow, false));
                    // Snap to nearest 15-minute timezone increment (ignore <60s clock jitter)
                    $toAppSeconds = abs($rawDiff) >= 60 ? (int) (round($rawDiff / 900) * 900) : 0;

                    return [
                        'radius_now' => $radiusNow,
                        'to_app_seconds' => $toAppSeconds,
                    ];
                }
            }
        } catch (Throwable) {
            // Fall back to app clock when offline or on SQLite
        }

        return [
            'radius_now' => $appNow->copy(),
            'to_app_seconds' => 0,
        ];
    }

    /**
     * Collect earliest login timestamps for the given usernames from BOTH FreeRADIUS `radacct`
     * (Accounting-Start) AND `radpostauth` (Access-Accept), respecting each voucher's `created_at`
     * (aligned to the RADIUS clock) so reused usernames don't inherit old sessions.
     *
     * @param  array<int, string>  $usernames
     * @param  array<string, Carbon|string|null>  $createdAtByLowerUser
     * @return array<string, string> Map of lowercase username => earliest valid timestamp string (in RADIUS clock)
     */
    public function getFirstLoginMap(
        array $usernames,
        array $createdAtByLowerUser = [],
        ?int $toAppSeconds = null,
    ): array {
        $clean = array_values(array_unique(array_filter(array_map(static fn ($u) => trim((string) $u), $usernames))));
        if (empty($clean)) {
            return [];
        }

        $offsetSec = $toAppSeconds ?? $this->getRadiusClockContext()['to_app_seconds'];
        $candidates = [];

        foreach (array_chunk($clean, 500) as $uChunk) {
            // 1. FreeRADIUS radacct (Accounting-Start)
            try {
                $acctRows = Radacct::query()
                    ->whereIn('username', $uChunk)
                    ->whereNotNull('acctstarttime')
                    ->orderBy('acctstarttime')
                    ->get(['username', 'acctstarttime']);

                foreach ($acctRows as $row) {
                    $key = strtolower((string) $row->username);
                    if ($row->acctstarttime) {
                        $candidates[$key][] = (string) $row->acctstarttime;
                    }
                }
            } catch (Throwable) {
                // Non-fatal if radacct unavailable
            }

            // 2. FreeRADIUS radpostauth (Access-Accept) — catches logins even if MikroTik
            //    radius-accounting was off or UDP 1813 Accounting-Start packet was lost
            try {
                $authRows = Radpostauth::query()
                    ->whereIn('username', $uChunk)
                    ->where('reply', 'Access-Accept')
                    ->whereNotNull('authdate')
                    ->orderBy('authdate')
                    ->get(['username', 'authdate']);

                foreach ($authRows as $row) {
                    $key = strtolower((string) $row->username);
                    if ($row->authdate) {
                        $candidates[$key][] = (string) $row->authdate;
                    }
                }
            } catch (Throwable) {
                // Table may not exist in minimal SQLite test fixtures or custom schemas
            }
        }

        $firstLoginMap = [];

        foreach ($candidates as $key => $timestamps) {
            $threshold = null;
            if (! empty($createdAtByLowerUser[$key])) {
                try {
                    $createdCarbon = $createdAtByLowerUser[$key] instanceof Carbon
                        ? $createdAtByLowerUser[$key]->copy()
                        : Carbon::parse($createdAtByLowerUser[$key]);
                    // Convert voucher created_at from PHP APP_TIMEZONE into RADIUS DB clock
                    $threshold = $createdCarbon->subSeconds($offsetSec)->subSeconds(60);
                } catch (Throwable) {
                    $threshold = null;
                }
            }

            $earliest = null;
            foreach ($timestamps as $ts) {
                try {
                    $parsed = Carbon::parse($ts);
                } catch (Throwable) {
                    continue;
                }

                if ($threshold && $parsed->lt($threshold)) {
                    continue;
                }

                if ($earliest === null || $parsed->lt($earliest)) {
                    $earliest = $parsed;
                }
            }

            if ($earliest !== null) {
                $firstLoginMap[$key] = $earliest->format('Y-m-d H:i:s');
            }
        }

        return $firstLoginMap;
    }

    /**
     * Stamp missing `Expiration` attributes into FreeRADIUS `radcheck` for newly-used vouchers,
     * and optionally kick & delete vouchers whose wall-clock expiration has passed (expire_mode = 'rem').
     *
     * @return array{marked: int, removed: int, kicked: int, skipped?: bool, error?: string|null}
     */
    public function process(
        bool $removeExpired = true,
        bool $kickOnline = true,
        int $throttleSeconds = 0,
    ): array {
        if ($throttleSeconds > 0) {
            $cacheKey = 'radiusops:voucher_expiration:last_run';
            if (! Cache::add($cacheKey, time(), $throttleSeconds)) {
                return ['marked' => 0, 'removed' => 0, 'kicked' => 0, 'skipped' => true, 'error' => null];
            }
        }

        $marked = 0;
        $removed = 0;
        $kicked = 0;

        try {
            $profiles = ServicePackage::query()->get()->keyBy('name');
            $vouchers = Voucher::query()->get();

            if ($vouchers->isEmpty()) {
                return ['marked' => 0, 'removed' => 0, 'kicked' => 0, 'error' => null];
            }

            $clock = $this->getRadiusClockContext();
            $radiusNow = $clock['radius_now'];
            $toAppSeconds = $clock['to_app_seconds'];

            $allUsernames = $vouchers->pluck('username')->unique()->values()->all();

            // 1. Preload existing Expiration attributes from radcheck in bulk
            $expMap = [];
            foreach (array_chunk($allUsernames, 500) as $uChunk) {
                $expRows = Radcheck::query()
                    ->where('attribute', 'Expiration')
                    ->whereIn('username', $uChunk)
                    ->get(['username', 'value']);

                foreach ($expRows as $er) {
                    $expMap[strtolower((string) $er->username)] = trim((string) $er->value);
                }
            }

            // 2. Preload first-login timestamps (radacct + radpostauth) for vouchers missing Expiration
            $needLoginCheck = [];
            $createdMap = [];
            foreach ($vouchers as $voucher) {
                $key = strtolower($voucher->username);
                if (! isset($expMap[$key]) || $expMap[$key] === '') {
                    $needLoginCheck[] = $voucher->username;
                    $createdMap[$key] = $voucher->created_at;
                }
            }

            $firstLoginMap = ! empty($needLoginCheck)
                ? $this->getFirstLoginMap($needLoginCheck, $createdMap, $toAppSeconds)
                : [];

            // 3. Evaluate expiration for every voucher in RADIUS clock
            $newExpirations = [];
            $seenNewExp = [];
            $expiredUsernames = [];
            $expiredIds = [];

            foreach ($vouchers as $voucher) {
                $profile = $profiles->get($voucher->profile);
                $expireMode = $profile?->expire_mode ?: 'rem';
                if (in_array($expireMode, ['unlimited', 'none'], true)) {
                    continue;
                }

                $validity = $voucher->validity ?: $profile?->validity;
                $validSeconds = RadiusStatusService::validityToSeconds($validity);
                if ($validSeconds <= 0) {
                    continue;
                }

                $key = strtolower($voucher->username);
                $expireAt = null;
                $needsMark = false;

                if (isset($expMap[$key]) && $expMap[$key] !== '') {
                    try {
                        $expireAt = Carbon::parse($expMap[$key]);
                    } catch (Throwable) {
                        $expireAt = null;
                    }
                } elseif (isset($firstLoginMap[$key])) {
                    try {
                        $firstLogin = Carbon::parse($firstLoginMap[$key]);
                        $expireAt = $firstLogin->copy()->addSeconds($validSeconds);
                        $needsMark = true;
                    } catch (Throwable) {
                        $expireAt = null;
                    }
                }

                if ($expireAt && $expireAt->lte($radiusNow) && $removeExpired && $expireMode === 'rem') {
                    $expiredUsernames[] = $voucher->username;
                    $expiredIds[] = $voucher->id;
                } elseif ($needsMark && $expireAt && ! isset($seenNewExp[$key])) {
                    $seenNewExp[$key] = true;
                    $newExpirations[] = [
                        'username' => $voucher->username,
                        'attribute' => 'Expiration',
                        'op' => ':=',
                        'value' => $expireAt->format('d M Y H:i:s'),
                    ];
                }
            }

            // 4. Bulk insert newly computed Expiration attributes into radcheck
            if (! empty($newExpirations)) {
                foreach (array_chunk($newExpirations, 500) as $chunk) {
                    Radcheck::insert($chunk);
                }
                $marked = count($newExpirations);
            }

            // 5. Kick & bulk delete expired users from FreeRADIUS + local vouchers
            if ($removeExpired && ! empty($expiredUsernames)) {
                $onlineExpired = [];
                foreach (array_chunk($expiredUsernames, 500) as $uChunk) {
                    $onlineRows = Radacct::query()
                        ->whereNull('acctstoptime')
                        ->whereIn('username', $uChunk)
                        ->pluck('username')
                        ->all();
                    $onlineExpired = array_merge($onlineExpired, $onlineRows);

                    Radcheck::query()->whereIn('username', $uChunk)->delete();
                    Radreply::query()->whereIn('username', $uChunk)->delete();
                    Radusergroup::query()->whereIn('username', $uChunk)->delete();
                }

                foreach (array_chunk($expiredIds, 500) as $idChunk) {
                    Voucher::query()->whereIn('id', $idChunk)->delete();
                }

                $removed = count($expiredIds);
                $onlineExpired = array_values(array_unique($onlineExpired));

                if ($kickOnline && ! empty($onlineExpired) && ! app()->runningUnitTests()) {
                    $routers = Router::query()
                        ->where('is_active', true)
                        ->whereIn('service_type', ['hotspot', 'both'])
                        ->orderBy('id')
                        ->get();

                    foreach ($routers as $router) {
                        try {
                            $mtService = MikrotikService::fromRouter($router, maxTimeout: 4);
                            foreach ($onlineExpired as $onlineUser) {
                                $kickRes = $mtService->kickActiveSession((string) $onlineUser, 'hotspot');
                                if (! empty($kickRes['kicked'])) {
                                    $kicked++;
                                }
                            }
                        } catch (Throwable) {
                            // Router offline — user already removed from RADIUS DB
                        }
                    }
                }
            }

            return [
                'marked' => $marked,
                'removed' => $removed,
                'kicked' => $kicked,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return [
                'marked' => $marked,
                'removed' => $removed,
                'kicked' => $kicked,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Detect which vouchers have already been used (Expiration in radcheck, radacct session, or radpostauth accept).
     *
     * @param  Collection<int, Voucher>  $vouchers
     * @return array<string, bool>
     */
    public function detectUsedUsernames(Collection $vouchers): array
    {
        if ($vouchers->isEmpty()) {
            return [];
        }

        $used = [];
        $usernames = $vouchers->pluck('username')->unique()->values()->all();
        $createdMap = [];
        foreach ($vouchers as $v) {
            $createdMap[strtolower($v->username)] = $v->created_at;
        }

        try {
            foreach (array_chunk($usernames, 500) as $uChunk) {
                $expUsers = Radcheck::query()
                    ->whereIn('username', $uChunk)
                    ->where('attribute', 'Expiration')
                    ->pluck('username')
                    ->all();

                foreach ($expUsers as $u) {
                    $used[strtolower((string) $u)] = true;
                }
            }

            $firstLogins = $this->getFirstLoginMap($usernames, $createdMap);
            foreach (array_keys($firstLogins) as $lowerUser) {
                $used[$lowerUser] = true;
            }
        } catch (Throwable) {
            // Fall back gracefully if RADIUS DB is offline
        }

        return $used;
    }
}
