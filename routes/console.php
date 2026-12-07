<?php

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

Schedule::command('vpn:sync-pending-profiles')
    ->everyMinute()
    ->withoutOverlapping();
