<?php

namespace App\Console\Commands;

use App\Events\RadiusSessionUpdated;
use App\Http\Controllers\Radius\SessionController;
use App\Services\SessionReconcilerService;
use App\Services\VoucherExpirationService;
use Illuminate\Console\Command;
use Throwable;

class WatchRadiusSessions extends Command
{
    protected $signature = 'radius:watch-sessions {--interval=2 : Polling interval in seconds}';

    protected $description = 'Watch FreeRADIUS radacct changes, reconcile stale MikroTik sessions, auto-expire vouchers, and broadcast realtime updates over Laravel Reverb';

    public function handle(
        SessionController $controller,
        SessionReconcilerService $reconciler,
        VoucherExpirationService $expirationService,
    ): int {
        $interval = max(1, (int) $this->option('interval'));
        $this->info("Watching FreeRADIUS radacct every {$interval}s (auto-reconciling stale sessions every 10s, auto-expiring vouchers every 30s)...");

        $lastSignature = null;
        $lastReconcileAt = 0.0;
        $lastExpireCheckAt = 0.0;

        while (true) {
            try {
                // Reconcile stale / disconnected MikroTik sessions every 10s so switched-WiFi clients drop out automatically
                $now = microtime(true);
                if (($now - $lastReconcileAt) >= 10.0) {
                    $rec = $reconciler->reconcile(null, force: true, throttleSeconds: 0);
                    $lastReconcileAt = $now;
                    $closedTotal = ($rec['closed_stale'] ?? 0) + ($rec['closed_duplicates'] ?? 0);
                    if ($closedTotal > 0) {
                        $this->line(sprintf(
                            '[%s] Auto-closed %d stale/duplicate radacct session(s)',
                            now()->format('H:i:s'),
                            $closedTotal
                        ));
                    }
                }

                // Mark newly-used vouchers' Expiration in FreeRADIUS and auto-remove expired vouchers every 30s
                if (($now - $lastExpireCheckAt) >= 30.0) {
                    $exp = $expirationService->process(removeExpired: true, kickOnline: true, throttleSeconds: 0);
                    $lastExpireCheckAt = $now;
                    if (($exp['marked'] ?? 0) > 0 || ($exp['removed'] ?? 0) > 0) {
                        $this->line(sprintf(
                            '[%s] Auto-expire: marked=%d, removed=%d, kicked=%d',
                            now()->format('H:i:s'),
                            $exp['marked'] ?? 0,
                            $exp['removed'] ?? 0,
                            $exp['kicked'] ?? 0
                        ));
                    }
                }

                $snapshot = $controller->buildGlobalSnapshot();

                $signature = md5(json_encode([
                    'connected' => $snapshot['radiusStatus']['connected'],
                    'sessions' => array_map(static fn (array $s): array => [
                        'k' => $s['key'],
                        'in' => $s['input_octets'],
                        'out' => $s['output_octets'],
                        'ip' => $s['framed_ip'],
                    ], $snapshot['sessions']),
                ]));

                if ($lastSignature !== null && $signature !== $lastSignature) {
                    broadcast(new RadiusSessionUpdated('radacct_changed', [
                        'sessions' => $snapshot['sessions'],
                        'summary' => $snapshot['summary'],
                        'radiusStatus' => $snapshot['radiusStatus'],
                        'lastSyncedAt' => $snapshot['lastSyncedAt'],
                        'message' => null,
                    ]));

                    $this->line(sprintf(
                        '[%s] Broadcasted update (%d active sessions)',
                        now()->format('H:i:s'),
                        $snapshot['summary']['total']
                    ));
                }

                $lastSignature = $signature;
            } catch (Throwable $e) {
                $this->warn('['.now()->format('H:i:s').'] Watch error: '.$e->getMessage());
            }

            sleep($interval);
        }
    }
}
