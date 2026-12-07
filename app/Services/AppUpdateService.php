<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Throwable;

class AppUpdateService
{
    private const CHECK_CACHE_KEY = 'radiusops:update:check_result';

    private const REPO_SLUG = 'FarhanAdiaswara/app-radius';

    private const REPO_BRANCH = 'main';

    /**
     * Parse structured release entries from CHANGELOG.md.
     *
     * @return array<int, array{version: string, date: string, sections: array<int, array{title: string, items: array<int, string>}>}>
     */
    public function parseChangelog(): array
    {
        $path = base_path('CHANGELOG.md');
        if (! is_file($path)) {
            return [];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
        $releases = [];
        $currentRelease = null;
        $currentSection = null;

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }

            if (preg_match('/^##\s+\[?([^\]\s]+)\]?\s*(?:-\s*(.+))?$/', $line, $m)) {
                if ($currentRelease !== null) {
                    if ($currentSection !== null) {
                        $currentRelease['sections'][] = $currentSection;
                        $currentSection = null;
                    }
                    $releases[] = $currentRelease;
                }

                $currentRelease = [
                    'version' => trim($m[1]),
                    'date' => trim((string) ($m[2] ?? '')),
                    'sections' => [],
                ];

                continue;
            }

            if ($currentRelease === null) {
                continue;
            }

            if (preg_match('/^###\s+(.+)$/', $line, $m)) {
                if ($currentSection !== null) {
                    $currentRelease['sections'][] = $currentSection;
                }
                $currentSection = [
                    'title' => trim($m[1]),
                    'items' => [],
                ];

                continue;
            }

            if (preg_match('/^[-*]\s+(.+)$/', $line, $m)) {
                if ($currentSection === null) {
                    $currentSection = ['title' => 'Perubahan', 'items' => []];
                }
                $currentSection['items'][] = trim($m[1]);
            }
        }

        if ($currentRelease !== null) {
            if ($currentSection !== null) {
                $currentRelease['sections'][] = $currentSection;
            }
            $releases[] = $currentRelease;
        }

        return $releases;
    }

    /**
     * Current installed version, git metadata, changelog, and background update status.
     *
     * @return array<string, mixed>
     */
    public function currentState(): array
    {
        $changelog = $this->parseChangelog();
        $currentVersion = $changelog[0]['version'] ?? '1.0.0';
        $git = $this->readLocalGitInfo();
        $canAutoUpdate = $this->canRunAutoUpdate();

        return [
            'currentVersion' => $currentVersion,
            'repoUrl' => 'https://github.com/'.self::REPO_SLUG,
            'branch' => $git['branch'] ?: self::REPO_BRANCH,
            'commit' => $git['commit'],
            'commitFull' => $git['commit_full'],
            'commitMessage' => $git['commit_message'],
            'commitDate' => $git['commit_date'],
            'recentCommits' => $git['recent_commits'],
            'changelog' => $changelog,
            'checkResult' => Cache::get(self::CHECK_CACHE_KEY),
            'updateStatus' => $this->readUpdateStatus(),
            'canAutoUpdate' => $canAutoUpdate,
            'isLinux' => PHP_OS_FAMILY === 'Linux',
            'installDir' => base_path(),
            'manualUpdateCommand' => 'sudo bash '.base_path('update.sh'),
            'sudoersSetupCommand' => sprintf(
                "echo 'www-data ALL=(root) NOPASSWD: /usr/bin/bash %s, /bin/bash %s' | sudo tee /etc/sudoers.d/app-radius-updater && sudo chmod 440 /etc/sudoers.d/app-radius-updater",
                base_path('update.sh'),
                base_path('update.sh')
            ),
        ];
    }

    /**
     * Check GitHub / git remote for newer commits on main.
     *
     * @return array<string, mixed>
     */
    public function checkForUpdates(): array
    {
        $git = $this->readLocalGitInfo();
        $localFull = $git['commit_full'];
        $localShort = $git['commit'];

        $remoteCommit = null;
        $remoteMessage = null;
        $remoteDate = null;
        $behindCount = 0;
        $incomingCommits = [];
        $source = 'git';
        $error = null;

        // 1. Prefer `git fetch origin main` if git repo is accessible
        $gitBin = $this->resolveGitBinary();
        if ($gitBin && is_dir(base_path('.git'))) {
            try {
                $fetch = Process::path(base_path())
                    ->timeout(15)
                    ->run([$gitBin, 'fetch', '--quiet', 'origin', self::REPO_BRANCH]);

                if ($fetch->successful()) {
                    $rev = Process::path(base_path())
                        ->timeout(5)
                        ->run([$gitBin, 'rev-parse', 'origin/'.self::REPO_BRANCH]);
                    $remoteCommit = trim($rev->output());

                    $countRes = Process::path(base_path())
                        ->timeout(5)
                        ->run([$gitBin, 'rev-list', '--count', 'HEAD..origin/'.self::REPO_BRANCH]);
                    $behindCount = max(0, (int) trim($countRes->output()));

                    if ($behindCount > 0) {
                        $logRes = Process::path(base_path())
                            ->timeout(5)
                            ->run([$gitBin, 'log', 'HEAD..origin/'.self::REPO_BRANCH, '--pretty=format:%h|%cI|%s', '-n', '20']);
                        $incomingCommits = $this->parseGitLogLines($logRes->output());
                        $remoteMessage = $incomingCommits[0]['message'] ?? null;
                        $remoteDate = $incomingCommits[0]['date'] ?? null;
                    } else {
                        $remoteMessage = $git['commit_message'];
                        $remoteDate = $git['commit_date'];
                    }
                }
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }

        // 2. Fallback to GitHub public Commits API if git fetch couldn't reach remote
        if ($remoteCommit === null || $remoteCommit === '') {
            $source = 'github_api';
            try {
                $res = Http::timeout(8)
                    ->withHeaders([
                        'Accept' => 'application/vnd.github+json',
                        'User-Agent' => 'RadiusOps-Updater',
                    ])
                    ->get('https://api.github.com/repos/'.self::REPO_SLUG.'/commits', [
                        'sha' => self::REPO_BRANCH,
                        'per_page' => 15,
                    ]);

                if ($res->successful() && is_array($res->json())) {
                    $commits = $res->json();
                    $error = null;
                    if (! empty($commits[0]['sha'])) {
                        $remoteCommit = (string) $commits[0]['sha'];
                        $remoteMessage = strtok((string) ($commits[0]['commit']['message'] ?? ''), "\n") ?: '';
                        $remoteDate = (string) ($commits[0]['commit']['committer']['date'] ?? '');

                        foreach ($commits as $c) {
                            $sha = (string) ($c['sha'] ?? '');
                            if ($localFull !== '' && str_starts_with($sha, $localFull)) {
                                break;
                            }
                            if ($localShort !== '' && str_starts_with($sha, $localShort)) {
                                break;
                            }
                            $incomingCommits[] = [
                                'hash' => substr($sha, 0, 7),
                                'date' => (string) ($c['commit']['committer']['date'] ?? ''),
                                'message' => strtok((string) ($c['commit']['message'] ?? ''), "\n") ?: '',
                            ];
                        }
                        $behindCount = count($incomingCommits);
                    }
                } else {
                    $error = 'Tidak dapat menghubungi GitHub (HTTP '.$res->status().').';
                }
            } catch (Throwable $e) {
                $error = 'Gagal memeriksa update dari GitHub: '.$e->getMessage();
            }
        }

        $result = [
            'checked_at' => now()->toIso8601String(),
            'source' => $source,
            'local_commit' => $localShort,
            'remote_commit' => $remoteCommit ? substr($remoteCommit, 0, 7) : null,
            'remote_message' => $remoteMessage,
            'remote_date' => $remoteDate,
            'has_update' => $behindCount > 0,
            'behind_count' => $behindCount,
            'incoming_commits' => $incomingCommits,
            'error' => $error,
        ];

        if ($error === null) {
            Cache::put(self::CHECK_CACHE_KEY, $result, now()->addMinutes(5));
        }

        return $result;
    }

    /**
     * Launch update.sh in background via least-privilege sudoers so PHP-FPM restart never causes HTTP 502.
     *
     * @return array{started: bool, message: string, status?: array<string, mixed>}
     */
    public function triggerUpdate(): array
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return [
                'started' => false,
                'message' => 'Auto-update via panel hanya tersedia di server Linux (Ubuntu/Debian). Di Windows jalankan git pull secara manual.',
            ];
        }

        $script = base_path('update.sh');
        if (! is_file($script)) {
            return [
                'started' => false,
                'message' => 'Script update.sh tidak ditemukan di direktori aplikasi.',
            ];
        }

        $current = $this->readUpdateStatus();
        if (($current['status'] ?? null) === 'running') {
            return [
                'started' => true,
                'message' => 'Proses update sedang berjalan di latar belakang.',
                'status' => $current,
            ];
        }

        $bash = is_executable('/usr/bin/bash') ? '/usr/bin/bash' : '/bin/bash';
        if (! $this->canRunAutoUpdate()) {
            return [
                'started' => false,
                'message' => 'Izin sudoers auto-update belum aktif di VM ini. Jalankan perintah aktivasi sudoers sekali di terminal SSH, lalu klik Update Sekarang lagi.',
            ];
        }

        // Write initial status immediately so UI starts polling cleanly
        $statusPath = storage_path('app/update-status.json');
        $logPath = storage_path('logs/app-update.log');
        @mkdir(dirname($statusPath), 0775, true);
        @mkdir(dirname($logPath), 0775, true);

        $initialStatus = [
            'status' => 'running',
            'step' => 'Memulai script update.sh...',
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
            'old_commit' => $this->readLocalGitInfo()['commit'] ?: null,
            'new_commit' => null,
            'error' => null,
        ];
        file_put_contents($statusPath, json_encode($initialStatus, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        file_put_contents($logPath, '['.now()->format('H:i:s')."] Memulai proses update...\n");

        Cache::forget(self::CHECK_CACHE_KEY);

        // Detach process so restarting php8.3-fpm at the end does not terminate the updater
        $cmd = sprintf(
            'nohup sudo -n %s %s >/dev/null 2>&1 &',
            escapeshellarg($bash),
            escapeshellarg($script)
        );
        Process::path(base_path())->timeout(5)->run(['/bin/sh', '-c', $cmd]);

        return [
            'started' => true,
            'message' => 'Proses update dimulai di latar belakang. Mohon tunggu hingga selesai.',
            'status' => $this->readUpdateStatus(),
        ];
    }

    /**
     * Read current background update status + log tail.
     *
     * @return array<string, mixed>
     */
    public function readUpdateStatus(): array
    {
        $statusPath = storage_path('app/update-status.json');
        $logPath = storage_path('logs/app-update.log');

        $status = [
            'status' => 'idle',
            'step' => null,
            'started_at' => null,
            'finished_at' => null,
            'old_commit' => null,
            'new_commit' => null,
            'error' => null,
            'log' => '',
        ];

        if (is_file($statusPath)) {
            $decoded = json_decode((string) @file_get_contents($statusPath), true);
            if (is_array($decoded)) {
                $status = array_merge($status, $decoded);
            }
        }

        // Prevent stuck "running" state older than 10 minutes
        if (($status['status'] ?? '') === 'running' && ! empty($status['started_at'])) {
            $startedTs = strtotime((string) $status['started_at']);
            if ($startedTs && (time() - $startedTs) > 600) {
                $status['status'] = 'failed';
                $status['error'] = 'Proses update melewati batas waktu (timeout). Periksa log update.';
            }
        }

        if (is_file($logPath)) {
            $rawLog = (string) @file_get_contents($logPath);
            $lines = explode("\n", str_replace("\r\n", "\n", $rawLog));
            $status['log'] = trim(implode("\n", array_slice($lines, -60)));
        }

        return $status;
    }

    private function canRunAutoUpdate(): bool
    {
        if (PHP_OS_FAMILY !== 'Linux' || app()->runningUnitTests()) {
            return false;
        }

        $script = base_path('update.sh');
        if (! is_file($script)) {
            return false;
        }

        try {
            // `sudo -n -l` reliably lists NOPASSWD rules for www-data across Debian/Ubuntu symlink layouts
            $list = Process::timeout(3)->run(['sudo', '-n', '-l']);
            if ($list->successful() && str_contains($list->output(), $script)) {
                return true;
            }

            $bash = is_executable('/usr/bin/bash') ? '/usr/bin/bash' : '/bin/bash';
            $res = Process::timeout(3)->run(['sudo', '-n', '-l', $bash, $script]);

            return $res->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{branch: string, commit: string, commit_full: string, commit_message: string, commit_date: string, recent_commits: array<int, array{hash: string, date: string, message: string}>}
     */
    private function readLocalGitInfo(): array
    {
        $info = [
            'branch' => self::REPO_BRANCH,
            'commit' => '',
            'commit_full' => '',
            'commit_message' => '',
            'commit_date' => '',
            'recent_commits' => [],
        ];

        $gitBin = $this->resolveGitBinary();
        if (! $gitBin || ! is_dir(base_path('.git'))) {
            return $info;
        }

        try {
            $branchRes = Process::path(base_path())->timeout(4)->run([$gitBin, 'rev-parse', '--abbrev-ref', 'HEAD']);
            if ($branchRes->successful()) {
                $info['branch'] = trim($branchRes->output()) ?: self::REPO_BRANCH;
            }

            $headRes = Process::path(base_path())->timeout(4)->run([$gitBin, 'log', '-1', '--pretty=format:%H|%h|%cI|%s']);
            if ($headRes->successful()) {
                $parts = explode('|', trim($headRes->output()), 4);
                $info['commit_full'] = $parts[0] ?? '';
                $info['commit'] = $parts[1] ?? '';
                $info['commit_date'] = $parts[2] ?? '';
                $info['commit_message'] = $parts[3] ?? '';
            }

            $recentRes = Process::path(base_path())->timeout(4)->run([$gitBin, 'log', '-n', '15', '--pretty=format:%h|%cI|%s']);
            if ($recentRes->successful()) {
                $info['recent_commits'] = $this->parseGitLogLines($recentRes->output());
            }
        } catch (Throwable) {
            // Non-fatal if git unavailable
        }

        return $info;
    }

    /**
     * @return array<int, array{hash: string, date: string, message: string}>
     */
    private function parseGitLogLines(string $output): array
    {
        $rows = [];
        foreach (explode("\n", trim($output)) as $line) {
            if ($line === '') {
                continue;
            }
            $parts = explode('|', $line, 3);
            if (count($parts) === 3) {
                $rows[] = [
                    'hash' => trim($parts[0]),
                    'date' => trim($parts[1]),
                    'message' => trim($parts[2]),
                ];
            }
        }

        return $rows;
    }

    private function resolveGitBinary(): ?string
    {
        foreach (['/usr/bin/git', '/usr/local/bin/git', 'C:\laragon\bin\git\cmd\git.exe', 'git'] as $candidate) {
            if ($candidate === 'git' || is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
