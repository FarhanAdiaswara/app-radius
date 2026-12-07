<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Services\BackupRestoreService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class BackupController extends Controller
{
    public function __construct(
        private readonly BackupRestoreService $backupService,
    ) {}

    public function index(): Response
    {
        return Inertia::render('Radius/Backup', $this->backupService->summary());
    }

    public function download(Request $request): HttpResponse|RedirectResponse
    {
        $validated = $request->validate([
            'include_radacct' => ['nullable', 'boolean'],
            'include_users' => ['nullable', 'boolean'],
        ]);

        try {
            $backup = $this->backupService->createBackup(
                includeRadacct: (bool) ($validated['include_radacct'] ?? true),
                includeUsers: (bool) ($validated['include_users'] ?? false),
                createdBy: $request->user()?->username ?? $request->user()?->name ?? 'admin',
            );

            return response($backup['binary'], 200, [
                'Content-Type' => 'application/gzip',
                'Content-Disposition' => 'attachment; filename="'.$backup['filename'].'"',
                'Content-Length' => (string) strlen($backup['binary']),
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.backup')
                ->with('error', 'Gagal membuat file backup: '.$e->getMessage());
        }
    }

    public function inspect(Request $request): JsonResponse
    {
        $request->validate([
            'backup_file' => ['required', 'file', 'max:51200'],
        ]);

        try {
            $raw = (string) file_get_contents($request->file('backup_file')->getRealPath());
            $payload = $this->backupService->parseBackup($raw);

            return response()->json([
                'ok' => true,
                'manifest' => $payload['manifest'],
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function restore(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'backup_file' => ['required', 'file', 'max:51200'],
            'restore_radius' => ['nullable', 'boolean'],
            'restore_radacct' => ['nullable', 'boolean'],
            'restore_users' => ['nullable', 'boolean'],
            'new_radius_server_ip' => ['nullable', 'string', 'max:128'],
            'push_mikrotik' => ['nullable', 'boolean'],
        ]);

        try {
            $raw = (string) file_get_contents($request->file('backup_file')->getRealPath());

            $result = $this->backupService->restoreBackup($raw, [
                'restore_radius' => (bool) ($validated['restore_radius'] ?? true),
                'restore_radacct' => (bool) ($validated['restore_radacct'] ?? true),
                'restore_users' => (bool) ($validated['restore_users'] ?? false),
                'new_radius_server_ip' => trim((string) ($validated['new_radius_server_ip'] ?? '')),
                'push_mikrotik' => (bool) ($validated['push_mikrotik'] ?? false),
                'current_user_id' => $request->user()?->id,
            ]);

            $panel = $result['panel'];
            $summaryParts = array_filter([
                ($panel['routers'] ?? 0).' Router/NAS',
                ($panel['service_packages'] ?? 0).' Profile',
                ($panel['vouchers'] ?? 0).' Voucher',
                ($panel['pppoe_users'] ?? 0).' PPPoE',
                ($panel['voucher_templates'] ?? 0).' Template',
                ($result['logos_restored'] ?? 0) > 0 ? "{$result['logos_restored']} File Logo" : null,
                ! empty($result['radius']) ? 'FreeRADIUS ('.($result['radius']['radcheck'] ?? 0).' radcheck, '.($result['radius']['nas'] ?? 0).' NAS)' : null,
                ! empty($result['freeradius_reloaded']) ? 'FreeRADIUS otomatis di-reload' : null,
                ($result['mikrotik_updated'] ?? 0) > 0 ? "{$result['mikrotik_updated']} MikroTik diperbarui ke IP baru" : null,
            ]);

            $msg = 'Restore berhasil: '.implode(', ', $summaryParts).'.';

            if (! empty($result['warnings'])) {
                return redirect()
                    ->route('radius.backup')
                    ->with('warning', $msg.' Catatan: '.implode('; ', $result['warnings']));
            }

            return redirect()
                ->route('radius.backup')
                ->with('success', $msg);
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.backup')
                ->with('error', 'Restore gagal: '.$e->getMessage());
        }
    }
}
