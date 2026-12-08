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
use RouterOS\Query;
use Throwable;

class RadiusStatusService
{
    /**
     * Look up expiration, profile, and active session status for a voucher/user.
     * Supports FreeRADIUS (`radius` DB) and optional MikroTik local Hotspot fallback.
     *
     * @return array<string, mixed>
     */
    public function lookup(string $username, ?int $routerId = null, string $source = 'auto', bool $allowMikrotikFallback = true): array
    {
        $uname = trim($username);

        $result = [
            'ok' => false,
            'found' => false,
            'username' => $uname,
            'source' => null,
            'profile' => null,
            'expired' => null,
            'validity' => null,
            'rate_limit' => null,
            'is_online' => false,
            'ip_address' => null,
            'mac_address' => null,
            'uptime_seconds' => 0,
            'input_octets' => 0,
            'output_octets' => 0,
            'first_login_at' => null,
            'error' => null,
        ];

        if ($uname === '') {
            $result['error'] = 'Username tidak boleh kosong.';

            return $result;
        }

        // 1. Check FreeRADIUS database first (default for this RADIUS-first app)
        if ($source !== 'local') {
            $radiusResult = $this->lookupFromRadius($uname);
            if ($radiusResult['found']) {
                return $radiusResult;
            }
            if ($source === 'radius') {
                return $radiusResult;
            }
            $result['error'] = $radiusResult['error'];
        }

        // 2. Fallback / explicit Local MikroTik Hotspot lookup (only when allowed — disabled on public /status to prevent unauthenticated MikroTik API DoS)
        if ($allowMikrotikFallback && $source !== 'radius') {
            $routers = $routerId
                ? Router::query()->whereKey($routerId)->get()
                : Router::query()->where('is_active', true)->orderBy('id')->get();

            foreach ($routers as $router) {
                $localResult = $this->lookupFromMikrotik($uname, $router);
                if ($localResult['found']) {
                    return $localResult;
                }
                if (! $result['error'] && $localResult['error']) {
                    $result['error'] = $localResult['error'];
                }
            }
        }

        // 3. Fallback to local Voucher metadata (if user hasn't been synced to RADIUS yet)
        $voucher = Voucher::query()->where('username', $uname)->latest()->first();
        if ($voucher) {
            $result['ok'] = true;
            $result['found'] = true;
            $result['source'] = 'voucher';
            $result['profile'] = $voucher->profile;
            $result['validity'] = $voucher->validity;
            $result['rate_limit'] = $voucher->rate_limit;
            $result['expired'] = $voucher->validity ?: 'Belum digunakan';
            $result['error'] = null;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function lookupFromRadius(string $uname): array
    {
        $result = [
            'ok' => false,
            'found' => false,
            'username' => $uname,
            'source' => 'radius',
            'profile' => null,
            'expired' => null,
            'validity' => null,
            'rate_limit' => null,
            'is_online' => false,
            'ip_address' => null,
            'mac_address' => null,
            'uptime_seconds' => 0,
            'input_octets' => 0,
            'output_octets' => 0,
            'first_login_at' => null,
            'error' => null,
        ];

        try {
            $checks = Radcheck::query()->where('username', $uname)->get();
            $group = Radusergroup::query()->where('username', $uname)->orderBy('priority')->first();
            $replies = Radreply::query()->where('username', $uname)->get();
            $voucher = Voucher::query()->where('username', $uname)->latest()->first();

            $activeSession = Radacct::query()
                ->where('username', $uname)
                ->whereNull('acctstoptime')
                ->orderByDesc('acctstarttime')
                ->first();

            if ($checks->isEmpty() && ! $activeSession && ! $group) {
                return $result;
            }

            $result['found'] = true;
            $result['profile'] = $group?->groupname ?: $voucher?->profile;

            $rateReply = $replies->firstWhere('attribute', 'Mikrotik-Rate-Limit');
            $result['rate_limit'] = $rateReply?->value ?: $voucher?->rate_limit;

            // Check explicit Expiration attribute in radcheck
            $expCheck = $checks->firstWhere('attribute', 'Expiration');
            if ($expCheck && trim((string) $expCheck->value) !== '') {
                $result['expired'] = trim((string) $expCheck->value);
            }

            // Determine validity string from Voucher or matching ServicePackage
            $validityStr = $voucher?->validity;
            if (! $validityStr && $result['profile']) {
                $pkg = ServicePackage::query()
                    ->where('mikrotik_group', $result['profile'])
                    ->orWhere('name', $result['profile'])
                    ->first();
                $validityStr = $pkg?->validity;
            }
            $result['validity'] = $validityStr;

            // Compute expiration dynamically from first radacct/radpostauth login + validity if Expiration attribute not set
            $firstAcctQuery = Radacct::query()
                ->where('username', $uname)
                ->whereNotNull('acctstarttime');

            if ($voucher?->created_at) {
                $firstAcctQuery->where('acctstarttime', '>=', $voucher->created_at->copy()->subSeconds(60));
            }

            $firstLogin = $firstAcctQuery->min('acctstarttime');

            if (! $firstLogin) {
                try {
                    $postAuthQuery = Radpostauth::query()
                        ->where('username', $uname)
                        ->where('reply', 'Access-Accept')
                        ->whereNotNull('authdate');

                    if ($voucher?->created_at) {
                        $postAuthQuery->where('authdate', '>=', $voucher->created_at->copy()->subSeconds(60));
                    }

                    $firstLogin = $postAuthQuery->min('authdate');
                } catch (Throwable) {
                    // Optional table
                }
            }

            if ($firstLogin) {
                $firstCarbon = Carbon::parse($firstLogin);
                $result['first_login_at'] = $firstCarbon->toIso8601String();

                if (! $result['expired'] && $validityStr) {
                    $seconds = self::validityToSeconds($validityStr);
                    if ($seconds > 0) {
                        $result['expired'] = $firstCarbon->copy()->addSeconds($seconds)->format('d M Y H:i:s');
                    }
                }
            } elseif (! $result['expired'] && $validityStr) {
                $result['expired'] = $validityStr;
            }

            // Populate live active session metrics if online
            if ($activeSession) {
                $result['is_online'] = true;
                $result['ip_address'] = $activeSession->framedipaddress;
                $result['mac_address'] = $activeSession->callingstationid;
                $result['input_octets'] = (int) ($activeSession->acctinputoctets ?? 0);
                $result['output_octets'] = (int) ($activeSession->acctoutputoctets ?? 0);

                $uptime = (int) ($activeSession->acctsessiontime ?? 0);
                if ($uptime <= 0 && $activeSession->acctstarttime) {
                    $uptime = max(0, (int) Carbon::parse($activeSession->acctstarttime)->diffInSeconds(now()));
                }
                $result['uptime_seconds'] = $uptime;
            }

            $result['ok'] = ! empty($result['expired']) || $result['found'];
        } catch (Throwable $e) {
            $result['error'] = 'Koneksi database FreeRADIUS gagal: '.$e->getMessage();
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function lookupFromMikrotik(string $uname, Router $router): array
    {
        $result = [
            'ok' => false,
            'found' => false,
            'username' => $uname,
            'source' => 'local',
            'profile' => null,
            'expired' => null,
            'validity' => null,
            'rate_limit' => null,
            'is_online' => false,
            'ip_address' => null,
            'mac_address' => null,
            'uptime_seconds' => 0,
            'input_octets' => 0,
            'output_octets' => 0,
            'first_login_at' => null,
            'error' => null,
        ];

        try {
            $service = MikrotikService::fromRouter($router, maxTimeout: 2);
            $client = $service->client();
            $users = $client->query(
                (new Query('/ip/hotspot/user/print'))->where('name', $uname)
            )->read();

            if (! is_array($users) || count($users) === 0) {
                return $result;
            }

            $userRow = $users[0];
            $result['found'] = true;
            $result['router_name'] = $router->name;
            $result['profile'] = $userRow['profile'] ?? null;

            $comment = trim((string) ($userRow['comment'] ?? ''));
            if ($comment !== '') {
                $result['expired'] = trim((string) preg_replace('/\s+[XN]$/', '', $comment));
            } else {
                $sch = $client->query(
                    (new Query('/system/scheduler/print'))->where('name', $uname)
                )->read();
                if (is_array($sch) && ! empty($sch[0]['next-run'])) {
                    $result['expired'] = trim((string) $sch[0]['next-run']);
                }
            }

            $active = $client->query(
                (new Query('/ip/hotspot/active/print'))->where('user', $uname)
            )->read();

            if (is_array($active) && count($active) > 0) {
                $result['is_online'] = true;
                $result['ip_address'] = $active[0]['address'] ?? null;
                $result['mac_address'] = $active[0]['mac-address'] ?? null;
                $result['input_octets'] = (int) ($active[0]['bytes-in'] ?? 0);
                $result['output_octets'] = (int) ($active[0]['bytes-out'] ?? 0);
            }

            $result['ok'] = true;
        } catch (Throwable $e) {
            $result['error'] = 'Gagal cek lokal MikroTik: '.$e->getMessage();
        }

        return $result;
    }

    /**
     * Parse Mikhmon/RADIUS/Indonesian validity notation into seconds.
     * Supports: 30d, 5h, 30m, 1w, 1d12h, "5 jam", "5j", "30 menit", "1 hari", "1 minggu", "1 bulan", "05:00:00".
     */
    public static function validityToSeconds(?string $validity): int
    {
        if (! $validity) {
            return 0;
        }

        $str = strtolower(trim($validity));
        if ($str === '') {
            return 0;
        }

        $total = 0;

        // 1. Parse HH:MM:SS clock format (e.g. "05:00:00" or "1d 05:00:00")
        if (preg_match('/(\d{1,3}):(\d{1,2}):(\d{1,2})/', $str, $clock)) {
            $total += ((int) $clock[1] * 3600) + ((int) $clock[2] * 60) + (int) $clock[3];
            $str = trim(str_replace($clock[0], ' ', $str));
        }

        // 2. Parse numeric + unit tokens (English, shorthand, and Indonesian; supports compact forms like "1d12h")
        if ($str !== '' && preg_match_all('/(\d+)\s*(bulan|bln|months?|mo|minggu|mgg|weeks?|wks?|hari|days?|jam|hours?|hrs?|menit|mnt|minutes?|mins?|detik|dtk|seconds?|secs?|[wdhjms])(?![a-z])/i', $str, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $num = (int) $m[1];
                $unit = strtolower($m[2]);
                $total += match (true) {
                    in_array($unit, ['bulan', 'bln', 'month', 'months', 'mo'], true) => $num * 2592000,
                    in_array($unit, ['minggu', 'mgg', 'week', 'weeks', 'wk', 'wks', 'w'], true) => $num * 604800,
                    in_array($unit, ['hari', 'day', 'days', 'd'], true) => $num * 86400,
                    in_array($unit, ['jam', 'hour', 'hours', 'hr', 'hrs', 'h', 'j'], true) => $num * 3600,
                    in_array($unit, ['menit', 'mnt', 'minute', 'minutes', 'min', 'mins', 'm'], true) => $num * 60,
                    in_array($unit, ['detik', 'dtk', 'second', 'seconds', 'sec', 'secs', 's'], true) => $num,
                    default => 0,
                };
            }
        }

        return $total;
    }
}
