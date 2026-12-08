<?php

use App\Http\Controllers\Auth\CustomLoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ProfileAccountController;
use App\Http\Controllers\Radius\BackupController;
use App\Http\Controllers\Radius\LogoController;
use App\Http\Controllers\Radius\NasController;
use App\Http\Controllers\Radius\PppoeUserController;
use App\Http\Controllers\Radius\ProfileController;
use App\Http\Controllers\Radius\QrController;
use App\Http\Controllers\Radius\SessionController;
use App\Http\Controllers\Radius\StatusController;
use App\Http\Controllers\Radius\TemplateController;
use App\Http\Controllers\Radius\UpdateController;
use App\Http\Controllers\Radius\VoucherController;
use App\Http\Controllers\Radius\VpnController;
use Illuminate\Support\Facades\Route;

// Public Mikhmon-compatible Status Endpoint (embeddable iframe & CORS JSON for MikroTik Login Page)
Route::get('/status', [StatusController::class, 'publicStatus'])
    ->middleware('throttle:60,1')
    ->name('status.public');

// Guest Authentication Routes (Custom Login via Email or Username)
Route::middleware('guest')->group(function () {
    Route::get('/login', [CustomLoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [CustomLoginController::class, 'login'])
        ->middleware('throttle:30,1')
        ->name('login.attempt');
});

// Authenticated Application Routes
Route::middleware('auth')->group(function () {
    Route::post('/logout', [CustomLoginController::class, 'logout'])->name('logout');

    Route::get('/', fn () => redirect()->route('dashboard'))->name('home');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/system-metrics', [DashboardController::class, 'systemMetrics'])
        ->middleware('throttle:60,1')
        ->name('dashboard.system-metrics');

    // Admin Account Profile
    Route::get('/profile', [ProfileAccountController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileAccountController::class, 'updateProfile'])->name('profile.update');
    Route::put('/profile/password', [ProfileAccountController::class, 'updatePassword'])
        ->middleware('throttle:6,1')
        ->name('profile.password');

    // FreeRADIUS & MikroTik Core + Adopted Mikhmon Modules
    Route::prefix('radius')->name('radius.')->group(function () {
        // Unified Router MikroTik & FreeRADIUS NAS Clients
        Route::get('/nas', [NasController::class, 'index'])->name('nas');
        Route::post('/nas', [NasController::class, 'store'])->name('nas.store');
        Route::put('/nas/{router}', [NasController::class, 'update'])->name('nas.update');
        Route::delete('/nas/{router}', [NasController::class, 'destroy'])->name('nas.destroy');
        Route::post('/nas/{router}/test', [NasController::class, 'testApi'])->name('nas.test');
        Route::post('/nas/{router}/configure-mikrotik', [NasController::class, 'configureMikrotik'])->name('nas.configure-mikrotik');
        Route::post('/nas/sync-router/{router}', [NasController::class, 'syncFromRouter'])->name('nas.sync-router');

        // VPN Tunnel Hub (MikroTik CHR Public IP -> Local FreeRADIUS + Branch Routers)
        Route::get('/vpn', [VpnController::class, 'index'])->name('vpn');
        Route::post('/vpn/hub', [VpnController::class, 'saveHub'])->name('vpn.hub.save');
        Route::post('/vpn/hub/sync', [VpnController::class, 'syncHub'])->name('vpn.hub.sync');
        Route::post('/vpn/vm/connect', [VpnController::class, 'connectVm'])
            ->middleware('throttle:10,1')
            ->name('vpn.vm.connect');
        Route::post('/vpn/vm/disconnect', [VpnController::class, 'disconnectVm'])
            ->middleware('throttle:10,1')
            ->name('vpn.vm.disconnect');
        Route::get('/vpn/vm/status', [VpnController::class, 'vmStatus'])->name('vpn.vm.status');
        Route::post('/vpn/peers', [VpnController::class, 'storePeer'])->name('vpn.peers.store');
        Route::post('/vpn/remote-peers', [VpnController::class, 'storeRemotePeer'])->name('vpn.remote-peers.store');
        Route::put('/vpn/peers/{peer}', [VpnController::class, 'updatePeer'])->name('vpn.peers.update');
        Route::post('/vpn/peers/{peer}/sync', [VpnController::class, 'syncPeer'])->name('vpn.peers.sync');
        Route::post('/vpn/peers/{peer}/auto-sync-profiles', [VpnController::class, 'autoSyncPeerProfiles'])->name('vpn.peers.auto-sync-profiles');
        Route::post('/vpn/peers/{peer}/toggle', [VpnController::class, 'togglePeer'])->name('vpn.peers.toggle');
        Route::get('/vpn/peers/{peer}/script', [VpnController::class, 'peerScript'])->name('vpn.peers.script');
        Route::delete('/vpn/peers/{peer}', [VpnController::class, 'destroyPeer'])->name('vpn.peers.destroy');
        Route::post('/vpn/port-forwards', [VpnController::class, 'storePortForward'])->name('vpn.pf.store');
        Route::put('/vpn/port-forwards/{portForward}', [VpnController::class, 'updatePortForward'])->name('vpn.pf.update');
        Route::post('/vpn/port-forwards/{portForward}/toggle', [VpnController::class, 'togglePortForward'])->name('vpn.pf.toggle');
        Route::delete('/vpn/port-forwards/{portForward}', [VpnController::class, 'destroyPortForward'])->name('vpn.pf.destroy');

        // RADIUS Profiles (radgroupcheck / radgroupreply + Mikrotik-Group Parent Queue)
        Route::get('/profiles', [ProfileController::class, 'index'])->name('profiles');
        Route::post('/profiles', [ProfileController::class, 'store'])->name('profiles.store');
        Route::put('/profiles/{profile}', [ProfileController::class, 'update'])->name('profiles.update');
        Route::delete('/profiles/{profile}', [ProfileController::class, 'destroy'])->name('profiles.destroy');
        Route::post('/profiles/sync', [ProfileController::class, 'syncAll'])->name('profiles.sync');

        // RADIUS Users & Batch Voucher Generator + Print / CSV / Import MikroTik / Check Expired (Hotspot)
        Route::get('/users', [VoucherController::class, 'index'])->name('users');
        Route::post('/users/single', [VoucherController::class, 'storeSingle'])->name('users.single');
        Route::put('/users/by-username', [VoucherController::class, 'updateByUsername'])->name('users.update-username');
        Route::post('/users/import-mikrotik/preview', [VoucherController::class, 'previewMikrotikImport'])->name('users.import-mikrotik.preview');
        Route::post('/users/import-mikrotik', [VoucherController::class, 'importFromMikrotik'])->name('users.import-mikrotik');
        Route::post('/users/bulk-profile', [VoucherController::class, 'bulkUpdateProfile'])->name('users.bulk-profile');
        Route::post('/users/check-expired', [VoucherController::class, 'checkExpired'])->name('users.check-expired');
        Route::get('/users/export-csv', [VoucherController::class, 'exportCsv'])->name('users.export-csv');
        Route::delete('/users/by-username', [VoucherController::class, 'destroyByUsername'])->name('users.destroy-username');

        // Dedicated PPPoE Subscribers (No Validity, No Voucher Print, with Isolir toggle)
        Route::get('/pppoe-users', [PppoeUserController::class, 'index'])->name('pppoe-users');
        Route::post('/pppoe-users', [PppoeUserController::class, 'store'])->name('pppoe-users.store');
        Route::put('/pppoe-users/{pppoeUser}', [PppoeUserController::class, 'update'])->name('pppoe-users.update');
        Route::post('/pppoe-users/{pppoeUser}/toggle', [PppoeUserController::class, 'toggleStatus'])->name('pppoe-users.toggle');
        Route::post('/pppoe-users/sync', [PppoeUserController::class, 'syncAll'])->name('pppoe-users.sync');
        Route::get('/pppoe-users/export-csv', [PppoeUserController::class, 'exportCsv'])->name('pppoe-users.export-csv');
        Route::delete('/pppoe-users/{pppoeUser}', [PppoeUserController::class, 'destroy'])->name('pppoe-users.destroy');

        // Voucher aliases & print sheet
        Route::get('/vouchers', [VoucherController::class, 'index'])->name('vouchers');
        Route::post('/vouchers/generate', [VoucherController::class, 'generate'])->name('vouchers.generate');
        Route::post('/vouchers/sync', [VoucherController::class, 'syncRadius'])->name('vouchers.sync');
        Route::get('/vouchers/print', [VoucherController::class, 'print'])->name('vouchers.print');
        Route::delete('/vouchers/batch', [VoucherController::class, 'destroyBatch'])->name('vouchers.destroy-batch');
        Route::put('/vouchers/{voucher}', [VoucherController::class, 'update'])->name('vouchers.update');
        Route::delete('/vouchers/{voucher}', [VoucherController::class, 'destroy'])->name('vouchers.destroy');

        // Active Sessions & Accounting (Realtime Reverb + Polling Fallback + MikroTik Kick + History)
        Route::get('/sessions', [SessionController::class, 'index'])->name('sessions');
        Route::get('/sessions/stream', [SessionController::class, 'stream'])->name('sessions.stream');
        Route::get('/sessions/history', [SessionController::class, 'history'])->name('sessions.history');
        Route::delete('/sessions/history', [SessionController::class, 'clearHistory'])->name('sessions.history.clear');
        Route::delete('/sessions/history/{radacctId}', [SessionController::class, 'destroyHistory'])->name('sessions.history.destroy');
        Route::post('/sessions/check-mikrotik', [SessionController::class, 'checkMikrotik'])->name('sessions.check-mikrotik');
        Route::post('/sessions/kick', [SessionController::class, 'kick'])->name('sessions.kick');

        // Dynamic Status Checker & Login Page Embed Guide
        Route::get('/status', [StatusController::class, 'index'])->name('status');

        // Upload Logo & Hotspot Branding
        Route::get('/logos', [LogoController::class, 'index'])->name('logos');
        Route::post('/logos', [LogoController::class, 'store'])->name('logos.store');
        Route::post('/logos/{logo}/default', [LogoController::class, 'setDefault'])->name('logos.default');
        Route::delete('/logos/{logo}', [LogoController::class, 'destroy'])->name('logos.destroy');
        Route::post('/logos/branding', [LogoController::class, 'updateBranding'])->name('logos.branding');

        // Voucher Template Editor
        Route::get('/templates', [TemplateController::class, 'index'])->name('templates');
        Route::post('/templates', [TemplateController::class, 'store'])->name('templates.store');
        Route::put('/templates/{template}', [TemplateController::class, 'update'])->name('templates.update');
        Route::post('/templates/{template}/reset', [TemplateController::class, 'reset'])->name('templates.reset');
        Route::delete('/templates/{template}', [TemplateController::class, 'destroy'])->name('templates.destroy');

        // Standalone QR Code Login & Wi-Fi Generator
        Route::get('/qr', [QrController::class, 'index'])->name('qr');

        // Portable Backup & Restore (VM Migration: Panel DB + FreeRADIUS DB + Logo Files)
        Route::get('/backup', [BackupController::class, 'index'])->name('backup');
        Route::post('/backup/download', [BackupController::class, 'download'])
            ->middleware('throttle:10,1')
            ->name('backup.download');
        Route::post('/backup/inspect', [BackupController::class, 'inspect'])
            ->middleware('throttle:15,1')
            ->name('backup.inspect');
        Route::post('/backup/restore', [BackupController::class, 'restore'])
            ->middleware('throttle:5,1')
            ->name('backup.restore');

        // Changelog & One-Click Application Update
        Route::get('/updates', [UpdateController::class, 'index'])->name('updates');
        Route::post('/updates/check', [UpdateController::class, 'check'])
            ->middleware('throttle:10,1')
            ->name('updates.check');
        Route::post('/updates/apply', [UpdateController::class, 'apply'])
            ->middleware('throttle:3,1')
            ->name('updates.apply');
        Route::get('/updates/status', [UpdateController::class, 'status'])->name('updates.status');
    });
});
