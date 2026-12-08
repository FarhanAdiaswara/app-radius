<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

class SystemMetricsService
{
    private const CACHE_KEY = 'radiusops:sys:metrics';

    private const CPU_PREV_KEY = 'radiusops:sys:cpu_prev';

    /**
     * Collect live VM / LXC container resource metrics (CPU, RAM, Disk, Swap, Uptime).
     * Pure PHP /proc & cgroup reader (zero shell subprocesses, safe & <5ms on Linux).
     *
     * @return array<string, mixed>
     */
    public function collect(bool $useCache = true): array
    {
        if ($useCache) {
            return Cache::remember(self::CACHE_KEY, 3, fn (): array => $this->readMetrics());
        }

        $data = $this->readMetrics();
        Cache::put(self::CACHE_KEY, $data, 3);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function readMetrics(): array
    {
        $isLinux = PHP_OS_FAMILY === 'Linux';

        $cpu = $isLinux ? $this->readLinuxCpu() : $this->readFallbackCpu();
        [$ram, $swap] = $isLinux ? $this->readLinuxMemoryAndSwap() : $this->readFallbackMemoryAndSwap();
        $disk = $this->readDisk();

        return [
            'platform' => PHP_OS_FAMILY,
            'hostname' => (string) (gethostname() ?: 'localhost'),
            'os' => $this->readOsName(),
            'kernel' => php_uname('r'),
            'php_version' => PHP_VERSION,
            'uptime_seconds' => $isLinux ? $this->readLinuxUptime() : null,
            'cpu' => $cpu,
            'ram' => $ram,
            'disk' => $disk,
            'swap' => $swap,
            'collected_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array{percent: float, cores: int, load_1m: float, load_5m: float, load_15m: float}
     */
    private function readLinuxCpu(): array
    {
        $cores = $this->readLinuxCpuCores();
        $load = function_exists('sys_getloadavg') ? (@sys_getloadavg() ?: [0.0, 0.0, 0.0]) : [0.0, 0.0, 0.0];
        $percent = 0.0;

        $sample1 = $this->readProcStatCpu();
        if ($sample1 !== null) {
            $now = microtime(true);
            $prev = Cache::get(self::CPU_PREV_KEY);

            if (is_array($prev) && isset($prev['total'], $prev['idle'], $prev['ts']) && ($now - (float) $prev['ts']) <= 60 && ($now - (float) $prev['ts']) >= 0.2) {
                $deltaTotal = $sample1['total'] - (float) $prev['total'];
                $deltaIdle = $sample1['idle'] - (float) $prev['idle'];
                if ($deltaTotal > 0) {
                    $percent = round(max(0.0, min(100.0, (1.0 - ($deltaIdle / $deltaTotal)) * 100.0)), 1);
                }
                Cache::put(self::CPU_PREV_KEY, ['total' => $sample1['total'], 'idle' => $sample1['idle'], 'ts' => $now], 120);
            } else {
                // Short 100ms sampling on cold start so first dashboard visit shows real CPU %
                usleep(100_000);
                $sample2 = $this->readProcStatCpu();
                $now2 = microtime(true);
                if ($sample2 !== null) {
                    $deltaTotal = $sample2['total'] - $sample1['total'];
                    $deltaIdle = $sample2['idle'] - $sample1['idle'];
                    if ($deltaTotal > 0) {
                        $percent = round(max(0.0, min(100.0, (1.0 - ($deltaIdle / $deltaTotal)) * 100.0)), 1);
                    }
                    Cache::put(self::CPU_PREV_KEY, ['total' => $sample2['total'], 'idle' => $sample2['idle'], 'ts' => $now2], 120);
                }
            }
        } elseif ($cores > 0 && isset($load[0])) {
            $percent = round(min(100.0, ((float) $load[0] / $cores) * 100.0), 1);
        }

        return [
            'percent' => $percent,
            'cores' => $cores,
            'load_1m' => round((float) ($load[0] ?? 0.0), 2),
            'load_5m' => round((float) ($load[1] ?? 0.0), 2),
            'load_15m' => round((float) ($load[2] ?? 0.0), 2),
        ];
    }

    /**
     * @return array{total: float, idle: float}|null
     */
    private function readProcStatCpu(): ?array
    {
        if (! is_readable('/proc/stat')) {
            return null;
        }

        $fh = @fopen('/proc/stat', 'r');
        if (! $fh) {
            return null;
        }
        $line = fgets($fh);
        fclose($fh);

        if (! is_string($line) || ! str_starts_with($line, 'cpu ')) {
            return null;
        }

        $parts = preg_split('/\s+/', trim($line));
        if (! is_array($parts) || count($parts) < 5) {
            return null;
        }

        $nums = array_map('floatval', array_slice($parts, 1));
        $idle = ($nums[3] ?? 0.0) + ($nums[4] ?? 0.0); // idle + iowait
        $total = array_sum($nums);

        return ['total' => $total, 'idle' => $idle];
    }

    private function readLinuxCpuCores(): int
    {
        // Respect Proxmox LXC cgroup v2 CPU quota when configured
        if (is_readable('/sys/fs/cgroup/cpu.max')) {
            $raw = trim((string) @file_get_contents('/sys/fs/cgroup/cpu.max'));
            $parts = preg_split('/\s+/', $raw);
            if (is_array($parts) && count($parts) >= 2 && is_numeric($parts[0]) && is_numeric($parts[1]) && (float) $parts[1] > 0) {
                $quotaCores = (int) ceil((float) $parts[0] / (float) $parts[1]);
                if ($quotaCores > 0) {
                    return $quotaCores;
                }
            }
        }

        if (is_readable('/proc/cpuinfo')) {
            $content = (string) @file_get_contents('/proc/cpuinfo');
            if ($content !== '' && preg_match_all('/^processor\s*:/m', $content, $m)) {
                return max(1, count($m[0]));
            }
        }

        return 1;
    }

    /**
     * Read RAM and Swap accurately on both Linux VMs and Proxmox LXC containers.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function readLinuxMemoryAndSwap(): array
    {
        $meminfo = [];
        if (is_readable('/proc/meminfo')) {
            $lines = @file('/proc/meminfo', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                if (preg_match('/^([A-Za-z0-9_()]+):\s+(\d+)/', $line, $m)) {
                    $meminfo[$m[1]] = (int) $m[2] * 1024; // kB -> bytes
                }
            }
        }

        $ramTotal = (int) ($meminfo['MemTotal'] ?? 0);
        $ramAvailable = isset($meminfo['MemAvailable'])
            ? (int) $meminfo['MemAvailable']
            : ((int) ($meminfo['MemFree'] ?? 0) + (int) ($meminfo['Buffers'] ?? 0) + (int) ($meminfo['Cached'] ?? 0));
        $ramUsed = max(0, $ramTotal - $ramAvailable);

        // Proxmox LXC cgroup v2 check (when LXCFS isn't masking host RAM)
        if (is_readable('/sys/fs/cgroup/memory.max') && is_readable('/sys/fs/cgroup/memory.current')) {
            $cgMaxRaw = trim((string) @file_get_contents('/sys/fs/cgroup/memory.max'));
            $cgCurRaw = trim((string) @file_get_contents('/sys/fs/cgroup/memory.current'));
            if (is_numeric($cgMaxRaw) && is_numeric($cgCurRaw)) {
                $cgMax = (int) $cgMaxRaw;
                $cgCur = (int) $cgCurRaw;
                if ($cgMax > 0 && ($ramTotal === 0 || $cgMax < $ramTotal)) {
                    $inactiveFile = 0;
                    if (is_readable('/sys/fs/cgroup/memory.stat')) {
                        $statText = (string) @file_get_contents('/sys/fs/cgroup/memory.stat');
                        if (preg_match('/^inactive_file\s+(\d+)/m', $statText, $m)) {
                            $inactiveFile = (int) $m[1];
                        }
                    }
                    $ramTotal = $cgMax;
                    $ramUsed = max(0, min($cgMax, $cgCur - $inactiveFile));
                    $ramAvailable = max(0, $ramTotal - $ramUsed);
                }
            }
        }

        $ramPercent = $ramTotal > 0 ? round(($ramUsed / $ramTotal) * 100, 1) : 0.0;

        $swapTotal = (int) ($meminfo['SwapTotal'] ?? 0);
        $swapFree = (int) ($meminfo['SwapFree'] ?? 0);
        $swapUsed = max(0, $swapTotal - $swapFree);

        if (is_readable('/sys/fs/cgroup/memory.swap.max') && is_readable('/sys/fs/cgroup/memory.swap.current')) {
            $cgSwapMaxRaw = trim((string) @file_get_contents('/sys/fs/cgroup/memory.swap.max'));
            $cgSwapCurRaw = trim((string) @file_get_contents('/sys/fs/cgroup/memory.swap.current'));
            if (is_numeric($cgSwapMaxRaw) && is_numeric($cgSwapCurRaw)) {
                $cgSwapMax = (int) $cgSwapMaxRaw;
                $cgSwapCur = (int) $cgSwapCurRaw;
                if ($swapTotal === 0 || $cgSwapMax < $swapTotal) {
                    $swapTotal = $cgSwapMax;
                    $swapUsed = max(0, min($cgSwapMax, $cgSwapCur));
                    $swapFree = max(0, $swapTotal - $swapUsed);
                }
            }
        }

        $swapPercent = $swapTotal > 0 ? round(($swapUsed / $swapTotal) * 100, 1) : 0.0;

        return [
            [
                'total_bytes' => $ramTotal,
                'used_bytes' => $ramUsed,
                'free_bytes' => $ramAvailable,
                'percent' => $ramPercent,
            ],
            [
                'enabled' => $swapTotal > 0,
                'total_bytes' => $swapTotal,
                'used_bytes' => $swapUsed,
                'free_bytes' => $swapFree,
                'percent' => $swapPercent,
            ],
        ];
    }

    /**
     * @return array{mount: string, total_bytes: int, used_bytes: int, free_bytes: int, percent: float}
     */
    private function readDisk(): array
    {
        $mount = PHP_OS_FAMILY === 'Linux' ? '/' : (substr(base_path(), 0, 3) ?: 'C:\\');
        try {
            $total = (float) (@disk_total_space($mount) ?: 0);
            $free = (float) (@disk_free_space($mount) ?: 0);
            $used = max(0.0, $total - $free);
            $percent = $total > 0 ? round(($used / $total) * 100, 1) : 0.0;

            return [
                'mount' => $mount,
                'total_bytes' => (int) $total,
                'used_bytes' => (int) $used,
                'free_bytes' => (int) $free,
                'percent' => $percent,
            ];
        } catch (Throwable) {
            return [
                'mount' => $mount,
                'total_bytes' => 0,
                'used_bytes' => 0,
                'free_bytes' => 0,
                'percent' => 0.0,
            ];
        }
    }

    private function readLinuxUptime(): ?int
    {
        if (! is_readable('/proc/uptime')) {
            return null;
        }
        $raw = trim((string) @file_get_contents('/proc/uptime'));
        $parts = preg_split('/\s+/', $raw);

        return (is_array($parts) && isset($parts[0]) && is_numeric($parts[0]))
            ? (int) floor((float) $parts[0])
            : null;
    }

    private function readOsName(): string
    {
        if (PHP_OS_FAMILY === 'Linux' && is_readable('/etc/os-release')) {
            $content = (string) @file_get_contents('/etc/os-release');
            if (preg_match('/^PRETTY_NAME="?([^"\r\n]+)"?/m', $content, $m)) {
                return trim($m[1]);
            }
        }

        return PHP_OS_FAMILY.' '.php_uname('r');
    }

    /**
     * @return array{percent: float, cores: int, load_1m: float, load_5m: float, load_15m: float}
     */
    private function readFallbackCpu(): array
    {
        $cores = max(1, (int) (getenv('NUMBER_OF_PROCESSORS') ?: 1));

        return [
            'percent' => 0.0,
            'cores' => $cores,
            'load_1m' => 0.0,
            'load_5m' => 0.0,
            'load_15m' => 0.0,
        ];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function readFallbackMemoryAndSwap(): array
    {
        return [
            [
                'total_bytes' => 0,
                'used_bytes' => 0,
                'free_bytes' => 0,
                'percent' => 0.0,
            ],
            [
                'enabled' => false,
                'total_bytes' => 0,
                'used_bytes' => 0,
                'free_bytes' => 0,
                'percent' => 0.0,
            ],
        ];
    }
}
