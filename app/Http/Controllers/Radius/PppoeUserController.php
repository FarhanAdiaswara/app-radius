<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\PppoeUser;
use App\Models\Radius\Radacct;
use App\Models\Radius\Radcheck;
use App\Models\Radius\Radreply;
use App\Models\Radius\Radusergroup;
use App\Models\Router;
use App\Models\ServicePackage;
use App\Services\MikrotikService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PppoeUserController extends Controller
{
    public function index(Request $request): Response
    {
        $profileFilter = trim((string) $request->query('profile', ''));
        $statusFilter = trim((string) $request->query('status', 'all'));
        $search = trim((string) $request->query('search', ''));

        $query = PppoeUser::query()->orderByDesc('id');

        if ($profileFilter !== '') {
            $query->where('profile', $profileFilter);
        }
        if ($statusFilter === 'active') {
            $query->where('is_active', true);
        } elseif ($statusFilter === 'disabled') {
            $query->where('is_active', false);
        }
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('customer_name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhere('static_ip', 'like', "%{$search}%")
                    ->orWhere('profile', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        $rows = $query->limit(500)->get();

        // Check live online PPPoE status from FreeRADIUS radacct
        $radiusConnected = true;
        $radiusError = null;
        $onlineMap = [];

        try {
            $usernames = $rows->pluck('username')->all();
            if (! empty($usernames)) {
                $activeRows = Radacct::query()
                    ->whereNull('acctstoptime')
                    ->whereIn('username', $usernames)
                    ->get(['username', 'framedipaddress', 'nasipaddress', 'callingstationid']);

                foreach ($activeRows as $ar) {
                    $onlineMap[strtolower((string) $ar->username)] = [
                        'ip' => $ar->framedipaddress,
                        'nas_ip' => $ar->nasipaddress,
                        'mac' => $ar->callingstationid,
                    ];
                }
            }
        } catch (Throwable $e) {
            $radiusConnected = false;
            $radiusError = $e->getMessage();
        }

        $users = $rows->map(function (PppoeUser $u) use ($onlineMap): array {
            $live = $onlineMap[strtolower($u->username)] ?? null;

            return [
                'id' => $u->id,
                'service_package_id' => $u->service_package_id,
                'customer_name' => $u->customer_name,
                'username' => $u->username,
                'password' => $u->password,
                'profile' => $u->profile ?: '-',
                'static_ip' => $u->static_ip,
                'caller_id' => $u->caller_id,
                'is_active' => (bool) $u->is_active,
                'synced_to_radius' => (bool) $u->synced_to_radius,
                'notes' => $u->notes,
                'is_online' => $live !== null,
                'live_ip' => $live['ip'] ?? null,
                'live_nas_ip' => $live['nas_ip'] ?? null,
            ];
        })->values();

        $pppoeProfiles = ServicePackage::query()
            ->where('service_type', 'pppoe')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'rate_limit', 'remote_pool', 'price']);

        return Inertia::render('Radius/PppoeUsers', [
            'users' => $users,
            'profiles' => $pppoeProfiles,
            'radiusConnected' => $radiusConnected,
            'radiusError' => $radiusError,
            'branding' => AppSetting::branding(),
            'filters' => [
                'profile' => $profileFilter,
                'status' => $statusFilter,
                'search' => $search,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'customer_name' => ['required', 'string', 'max:150'],
            'username' => ['required', 'string', 'max:120', 'unique:pppoe_users,username'],
            'password' => ['required', 'string', 'max:120'],
            'service_package_id' => ['nullable', 'integer', 'exists:service_packages,id'],
            'profile' => ['nullable', 'string', 'max:120'],
            'static_ip' => ['nullable', 'ip'],
            'caller_id' => ['nullable', 'string', 'max:64'],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'username.unique' => 'Username PPPoE tersebut sudah digunakan pelanggan lain.',
            'static_ip.ip' => 'Format IP Statis tidak valid (contoh: 100.64.1.10).',
        ]);

        $pkg = ! empty($validated['service_package_id'])
            ? ServicePackage::find($validated['service_package_id'])
            : (! empty($validated['profile'])
                ? ServicePackage::query()->where('service_type', 'pppoe')->where('name', $validated['profile'])->first()
                : null);

        $user = PppoeUser::create([
            'service_package_id' => $pkg?->id,
            'customer_name' => trim($validated['customer_name']),
            'username' => trim($validated['username']),
            'password' => trim($validated['password']),
            'profile' => trim((string) ($validated['profile'] ?? '')) ?: ($pkg?->name ?: null),
            'static_ip' => trim((string) ($validated['static_ip'] ?? '')) ?: null,
            'caller_id' => trim((string) ($validated['caller_id'] ?? '')) ?: null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'synced_to_radius' => false,
            'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
        ]);

        try {
            $this->pushToRadius($user);
            $user->update(['synced_to_radius' => true]);

            return redirect()
                ->route('radius.pppoe-users')
                ->with('success', "Pelanggan PPPoE \"{$user->customer_name}\" ({$user->username}) berhasil ditambahkan.");
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.pppoe-users')
                ->with('warning', "Pelanggan PPPoE tersimpan lokal, namun gagal sync ke FreeRADIUS: {$e->getMessage()}");
        }
    }

    public function update(Request $request, PppoeUser $pppoeUser): RedirectResponse
    {
        $validated = $request->validate([
            'customer_name' => ['required', 'string', 'max:150'],
            'username' => ['required', 'string', 'max:120', Rule::unique('pppoe_users', 'username')->ignore($pppoeUser->id)],
            'password' => ['required', 'string', 'max:120'],
            'service_package_id' => ['nullable', 'integer', 'exists:service_packages,id'],
            'profile' => ['nullable', 'string', 'max:120'],
            'static_ip' => ['nullable', 'ip'],
            'caller_id' => ['nullable', 'string', 'max:64'],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'username.unique' => 'Username PPPoE tersebut sudah digunakan pelanggan lain.',
            'static_ip.ip' => 'Format IP Statis tidak valid.',
        ]);

        $oldUsername = $pppoeUser->username;
        $wasActive = $pppoeUser->is_active;

        $pkg = ! empty($validated['service_package_id'])
            ? ServicePackage::find($validated['service_package_id'])
            : (! empty($validated['profile'])
                ? ServicePackage::query()->where('service_type', 'pppoe')->where('name', $validated['profile'])->first()
                : null);

        $pppoeUser->update([
            'service_package_id' => $pkg?->id,
            'customer_name' => trim($validated['customer_name']),
            'username' => trim($validated['username']),
            'password' => trim($validated['password']),
            'profile' => trim((string) ($validated['profile'] ?? '')) ?: ($pkg?->name ?: null),
            'static_ip' => trim((string) ($validated['static_ip'] ?? '')) ?: null,
            'caller_id' => trim((string) ($validated['caller_id'] ?? '')) ?: null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
        ]);

        try {
            if ($oldUsername !== $pppoeUser->username) {
                $this->deleteFromRadius($oldUsername);
            }
            $this->pushToRadius($pppoeUser);
            $pppoeUser->update(['synced_to_radius' => true]);

            if ($wasActive && ! $pppoeUser->is_active) {
                $this->kickActivePppoe($pppoeUser->username);
            }

            return redirect()
                ->route('radius.pppoe-users')
                ->with('success', "Data pelanggan PPPoE \"{$pppoeUser->customer_name}\" berhasil diperbarui.");
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.pppoe-users')
                ->with('warning', "Data pelanggan diperbarui lokal, namun gagal sync ke FreeRADIUS: {$e->getMessage()}");
        }
    }

    public function toggleStatus(PppoeUser $pppoeUser): RedirectResponse
    {
        $pppoeUser->update(['is_active' => ! $pppoeUser->is_active]);

        try {
            $this->pushToRadius($pppoeUser);
            $pppoeUser->update(['synced_to_radius' => true]);

            if (! $pppoeUser->is_active) {
                $this->kickActivePppoe($pppoeUser->username);
            }

            $label = $pppoeUser->is_active ? 'diaktifkan kembali' : 'diisolir (nonaktif)';

            return redirect()
                ->route('radius.pppoe-users')
                ->with('success', "Pelanggan PPPoE \"{$pppoeUser->customer_name}\" berhasil {$label}.");
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.pppoe-users')
                ->with('warning', 'Status diperbarui lokal, namun gagal sync ke FreeRADIUS: '.$e->getMessage());
        }
    }

    public function destroy(PppoeUser $pppoeUser): RedirectResponse
    {
        $name = $pppoeUser->customer_name;
        $username = $pppoeUser->username;

        try {
            $this->deleteFromRadius($username);
            $this->kickActivePppoe($username);
        } catch (Throwable) {
            // Non-fatal
        }

        $pppoeUser->delete();

        return redirect()
            ->route('radius.pppoe-users')
            ->with('success', "Pelanggan PPPoE \"{$name}\" ({$username}) berhasil dihapus.");
    }

    public function syncAll(): RedirectResponse
    {
        $users = PppoeUser::query()->get();
        if ($users->isEmpty()) {
            return redirect()
                ->route('radius.pppoe-users')
                ->with('success', '0 user PPPoE untuk disinkronkan.');
        }

        try {
            $this->pushBatchToRadius($users);

            $ids = $users->pluck('id')->all();
            foreach (array_chunk($ids, 500) as $idChunk) {
                PppoeUser::query()->whereIn('id', $idChunk)->update(['synced_to_radius' => true]);
            }
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.pppoe-users')
                ->with('error', 'Gagal sync PPPoE users ke FreeRADIUS: '.$e->getMessage());
        }

        return redirect()
            ->route('radius.pppoe-users')
            ->with('success', "{$users->count()} user PPPoE berhasil disinkronkan ke FreeRADIUS.");
    }

    public function exportCsv(): StreamedResponse
    {
        $rows = PppoeUser::query()->orderBy('customer_name')->get();
        $filename = 'pppoe-users-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['No', 'Nama Pelanggan', 'Username', 'Password', 'Profile', 'IP Statis', 'Caller-ID', 'Status', 'Catatan']);
            foreach ($rows as $idx => $u) {
                fputcsv($out, [
                    $idx + 1,
                    $this->csvSafe($u->customer_name),
                    $this->csvSafe($u->username),
                    $this->csvSafe($u->password),
                    $this->csvSafe($u->profile),
                    $this->csvSafe($u->static_ip ?: 'Pool'),
                    $this->csvSafe($u->caller_id ?: '-'),
                    $u->is_active ? 'Aktif' : 'Isolir',
                    $this->csvSafe($u->notes ?: '-'),
                ]);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function csvSafe(?string $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }

    /**
     * Bulk sync PPPoE users to FreeRADIUS without N+1 queries.
     *
     * @param  iterable<int, PppoeUser>  $users
     */
    private function pushBatchToRadius(iterable $users): void
    {
        $usernames = [];
        $radcheckRows = [];
        $radreplyRows = [];
        $radgroupRows = [];

        foreach ($users as $user) {
            $usernames[] = $user->username;

            $radcheckRows[] = [
                'username' => $user->username,
                'attribute' => 'Cleartext-Password',
                'op' => ':=',
                'value' => $user->password,
            ];

            if (! $user->is_active) {
                $radcheckRows[] = [
                    'username' => $user->username,
                    'attribute' => 'Auth-Type',
                    'op' => ':=',
                    'value' => 'Reject',
                ];
            }

            if (! empty($user->caller_id)) {
                $radcheckRows[] = [
                    'username' => $user->username,
                    'attribute' => 'Calling-Station-Id',
                    'op' => '==',
                    'value' => trim($user->caller_id),
                ];
            }

            $radreplyRows[] = [
                'username' => $user->username,
                'attribute' => 'Service-Type',
                'op' => ':=',
                'value' => 'Framed-User',
            ];

            $radreplyRows[] = [
                'username' => $user->username,
                'attribute' => 'Framed-Protocol',
                'op' => ':=',
                'value' => 'PPP',
            ];

            if (! empty($user->static_ip)) {
                $radreplyRows[] = [
                    'username' => $user->username,
                    'attribute' => 'Framed-IP-Address',
                    'op' => ':=',
                    'value' => trim($user->static_ip),
                ];
            }

            if (! empty($user->profile)) {
                $radgroupRows[] = [
                    'username' => $user->username,
                    'groupname' => $user->profile,
                    'priority' => 1,
                ];
            }
        }

        if (empty($usernames)) {
            return;
        }

        foreach (array_chunk($usernames, 500) as $uChunk) {
            Radcheck::query()->whereIn('username', $uChunk)->delete();
            Radreply::query()->whereIn('username', $uChunk)->delete();
            Radusergroup::query()->whereIn('username', $uChunk)->delete();
        }

        foreach (array_chunk($radcheckRows, 500) as $chunk) {
            Radcheck::insert($chunk);
        }

        foreach (array_chunk($radreplyRows, 500) as $chunk) {
            Radreply::insert($chunk);
        }

        foreach (array_chunk($radgroupRows, 500) as $chunk) {
            Radusergroup::insert($chunk);
        }
    }

    private function pushToRadius(PppoeUser $user): void
    {
        $this->deleteFromRadius($user->username);

        Radcheck::create([
            'username' => $user->username,
            'attribute' => 'Cleartext-Password',
            'op' => ':=',
            'value' => $user->password,
        ]);

        if (! $user->is_active) {
            Radcheck::create([
                'username' => $user->username,
                'attribute' => 'Auth-Type',
                'op' => ':=',
                'value' => 'Reject',
            ]);
        }

        if (! empty($user->caller_id)) {
            Radcheck::create([
                'username' => $user->username,
                'attribute' => 'Calling-Station-Id',
                'op' => '==',
                'value' => trim($user->caller_id),
            ]);
        }

        Radreply::create([
            'username' => $user->username,
            'attribute' => 'Service-Type',
            'op' => ':=',
            'value' => 'Framed-User',
        ]);

        Radreply::create([
            'username' => $user->username,
            'attribute' => 'Framed-Protocol',
            'op' => ':=',
            'value' => 'PPP',
        ]);

        if (! empty($user->static_ip)) {
            Radreply::create([
                'username' => $user->username,
                'attribute' => 'Framed-IP-Address',
                'op' => ':=',
                'value' => trim($user->static_ip),
            ]);
        }

        if (! empty($user->profile)) {
            Radusergroup::create([
                'username' => $user->username,
                'groupname' => $user->profile,
                'priority' => 1,
            ]);
        }
    }

    private function deleteFromRadius(string $username): void
    {
        Radcheck::query()->where('username', $username)->delete();
        Radreply::query()->where('username', $username)->delete();
        Radusergroup::query()->where('username', $username)->delete();
    }

    private function kickActivePppoe(string $username): void
    {
        try {
            $active = Radacct::query()
                ->where('username', $username)
                ->whereNull('acctstoptime')
                ->first();

            if (! $active) {
                return;
            }

            $router = $active->nasipaddress
                ? Router::query()->where('host', $active->nasipaddress)->first()
                : Router::query()->where('is_active', true)->first();

            if ($router) {
                MikrotikService::fromRouter($router)->kickActiveSession($username, 'pppoe');
            }
        } catch (Throwable) {
            // Non-fatal
        }
    }
}
