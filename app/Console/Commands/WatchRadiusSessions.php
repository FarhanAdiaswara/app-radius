<?php

namespace App\Console\Commands;

use App\Events\RadiusSessionUpdated;
use App\Http\Controllers\Radius\SessionController;
use Illuminate\Console\Command;
use Throwable;

class WatchRadiusSessions extends Command
{
    protected $signature = 'radius:watch-sessions {--interval=2 : Polling interval in seconds}';

    protected $description = 'Watch FreeRADIUS radacct changes and broadcast realtime updates over Laravel Reverb';

    public function handle(SessionController $controller): int
    {
        $interval = max(1, (int) $this->option('interval'));
        $this->info("Watching FreeRADIUS radacct every {$interval}s and broadcasting via Reverb...");

        $lastSignature = null;

        while (true) {
            try {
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
