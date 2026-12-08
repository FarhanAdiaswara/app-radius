<?php

use App\Services\SessionReconcilerService;
use App\Services\VoucherExpirationService;
use App\Services\VpnHubService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('vpn:sync-pending-profiles', function (VpnHubService $vpnService) {
    $res = $vpnService->syncAllPendingBranchProfiles();
    $this->info("Pending: {$res['pending']} | Synced: {$res['synced']} | Profiles created: {$res['created']}");
})->purpose('Otomatis push profil RadiusOps ke MikroTik cabang yang baru terhubung lewat VPN');

Artisan::command('radius:reconcile-sessions', function (SessionReconcilerService $reconciler) {
    $res = $reconciler->reconcile(null, force: true, throttleSeconds: 0);
    $this->info("Routers checked: {$res['checked_routers']} | Stale closed: {$res['closed_stale']} | Duplicates closed: {$res['closed_duplicates']}");
})->purpose('Tutup otomatis sesi radacct yang sudah putus di MikroTik Hotspot/PPPoE');

Artisan::command('radius:check-expired', function (VoucherExpirationService $expirationService) {
    $res = $expirationService->process(removeExpired: true, kickOnline: true, throttleSeconds: 0);
    $this->info("Marked: {$res['marked']} | Removed: {$res['removed']} | Kicked: {$res['kicked']}".(! empty($res['error']) ? " | Error: {$res['error']}" : ''));
})->purpose('Otomatis tandai waktu expired voucher terpakai dan hapus voucher yang sudah kedaluwarsa');

Schedule::command('vpn:sync-pending-profiles')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('radius:reconcile-sessions')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('radius:check-expired')
    ->everyMinute()
    ->withoutOverlapping();
