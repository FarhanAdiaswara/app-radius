<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\HotspotLogo;
use App\Models\PppoeUser;
use App\Models\Radius\Radacct;
use App\Models\Radius\Radcheck;
use App\Models\Radius\Radreply;
use App\Models\Radius\Radusergroup;
use App\Models\Router;
use App\Models\ServicePackage;
use App\Models\Voucher;
use App\Models\VoucherTemplate;
use App\Services\MikrotikService;
use App\Services\RadiusStatusService;
use App\Services\TemplateSanitizer;
use App\Services\VoucherRenderer;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class VoucherController extends Controller
{
    public function index(Request $request): Response
    {
        $batch = trim((string) $request->query('batch', ''));
        $profileFilter = trim((string) $request->query('profile', ''));
        $search = trim((string) $request->query('search', ''));

        $query = Voucher::query()->orderByDesc('id');

        if ($batch !== '') {
            $query->where(function ($q) use ($batch) {
                $q->where('batch_code', $batch)->orWhere('comment', $batch);
            });
        }

        if ($profileFilter !== '') {
            $query->where('profile', $profileFilter);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('username', 'like', "%{$search}%")
                    ->orWhere('profile', 'like', "%{$search}%")
                    ->orWhere('comment', 'like', "%{$search}%")
                    ->orWhere('batch_code', 'like', "%{$search}%");
            });
        }

        $localVouchers = $query->get([
            'id',
            'username',
            'password',
            'user_mode',
            'profile',
            'validity',
            'rate_limit',
            'price',
            'batch_code',
            'comment',
            'synced_to_radius',
            'created_at',
        ]);

        // Enrich with FreeRADIUS live status (Online / Unused / Exp / Expired) + any external radcheck users
        $radiusConnected = true;
        $radiusError = null;
        $onlineMap = [];
        $expMap = [];
        $firstLoginMap = [];
        $externalRows = [];

        try {
            $localUsernames = $localVouchers->pluck('username')->all();
            $radUsers = collect();

            // Fetch external FreeRADIUS radcheck users first so we can scope ALL radcheck/radusergroup/radacct queries
            if ($batch === '') {
                $knownMap = [];
                if ($profileFilter === '' && $search === '') {
                    foreach ($localVouchers as $v) {
                        $knownMap[strtolower($v->username)] = true;
                    }
                } else {
                    foreach (Voucher::query()->pluck('username')->all() as $localU) {
                        $knownMap[strtolower((string) $localU)] = true;
                    }
                }
                foreach (PppoeUser::query()->pluck('username')->all() as $pppoeU) {
                    $knownMap[strtolower((string) $pppoeU)] = true;
                }

                $radUsers = Radcheck::query()
                    ->where('attribute', 'Cleartext-Password')
                    ->orderByDesc('id')
                    ->limit(300)
                    ->get(['id', 'username', 'value'])
                    ->filter(fn ($ru) => ! isset($knownMap[strtolower((string) $ru->username)]))
                    ->values();
            }

            $externalUsernames = $radUsers->pluck('username')->all();
            $allTargetUsernames = array_values(array_unique(array_merge($localUsernames, $externalUsernames)));

            if (! empty($allTargetUsernames)) {
                foreach (array_chunk($allTargetUsernames, 500) as $uChunk) {
                    $onlineUsernames = Radacct::query()
                        ->whereNull('acctstoptime')
                        ->whereIn('username', $uChunk)
                        ->pluck('username')
                        ->all();
                    foreach ($onlineUsernames as $u) {
                        $onlineMap[strtolower((string) $u)] = true;
                    }

                    $expRows = Radcheck::query()
                        ->where('attribute', 'Expiration')
                        ->whereIn('username', $uChunk)
                        ->get(['username', 'value']);
                    foreach ($expRows as $er) {
                        $expMap[strtolower((string) $er->username)] = trim((string) $er->value);
                    }
                }
            }

            if (! empty($localUsernames)) {
                foreach (array_chunk($localUsernames, 500) as $uChunk) {
                    $firstLogins = Radacct::query()
                        ->selectRaw('username, MIN(acctstarttime) as first_login')
                        ->whereIn('username', $uChunk)
                        ->whereNotNull('acctstarttime')
                        ->groupBy('username')
                        ->pluck('first_login', 'username');
                    foreach ($firstLogins as $u => $ts) {
                        $firstLoginMap[strtolower((string) $u)] = $ts;
                    }
                }
            }

            if ($radUsers->isNotEmpty()) {
                $radGroups = Radusergroup::query()
                    ->whereIn('username', $externalUsernames)
                    ->orderBy('priority')
                    ->pluck('groupname', 'username');

                foreach ($radUsers as $ru) {
                    $key = strtolower((string) $ru->username);
                    $grp = (string) ($radGroups[$ru->username] ?? '');
                    if ($profileFilter !== '' && $grp !== $profileFilter) {
                        continue;
                    }
                    if ($search !== '' && ! str_contains($key, strtolower($search)) && ! str_contains(strtolower($grp), strtolower($search))) {
                        continue;
                    }
                    $externalRows[] = [
                        'id' => null,
                        'username' => (string) $ru->username,
                        'password' => (string) $ru->value,
                        'user_mode' => $ru->username === $ru->value ? 'vc' : 'up',
                        'profile' => $grp ?: '-',
                        'validity' => null,
                        'rate_limit' => null,
                        'price' => 0,
                        'batch_code' => '',
                        'comment' => '-',
                        'synced_to_radius' => true,
                        'status_type' => isset($onlineMap[$key]) ? 'online' : (isset($expMap[$key]) ? 'exp' : 'unused'),
                        'status_label' => isset($onlineMap[$key])
                            ? 'Online'
                            : (isset($expMap[$key]) ? 'Exp: '.$expMap[$key] : 'Unused'),
                        'is_used' => isset($onlineMap[$key]) || isset($expMap[$key]),
                    ];
                }
            }
        } catch (Throwable $e) {
            $radiusConnected = false;
            $radiusError = $e->getMessage();
        }

        $users = [];

        foreach ($localVouchers as $v) {
            $key = strtolower($v->username);
            $statusType = 'unused';
            $statusLabel = 'Unused';

            if (isset($onlineMap[$key])) {
                $statusType = 'online';
                $statusLabel = 'Online';
            } elseif (isset($expMap[$key]) && $expMap[$key] !== '') {
                try {
                    $expAt = Carbon::parse($expMap[$key]);
                    if ($expAt->isPast()) {
                        $statusType = 'expired';
                        $statusLabel = 'Expired';
                    } else {
                        $statusType = 'exp';
                        $statusLabel = 'Exp: '.$expAt->format('d M H:i');
                    }
                } catch (Throwable) {
                    $statusType = 'exp';
                    $statusLabel = $expMap[$key];
                }
            } elseif (isset($firstLoginMap[$key]) && $v->validity) {
                $sec = RadiusStatusService::validityToSeconds($v->validity);
                if ($sec > 0) {
                    $expAt = Carbon::parse($firstLoginMap[$key])->addSeconds($sec);
                    if ($expAt->isPast()) {
                        $statusType = 'expired';
                        $statusLabel = 'Expired';
                    } else {
                        $statusType = 'exp';
                        $statusLabel = 'Exp: '.$expAt->format('d M H:i');
                    }
                }
            }

            $users[] = [
                'id' => $v->id,
                'username' => $v->username,
                'password' => $v->password,
                'user_mode' => $v->user_mode,
                'profile' => $v->profile ?: '-',
                'validity' => $v->validity,
                'rate_limit' => $v->rate_limit,
                'price' => (float) $v->price,
                'batch_code' => $v->batch_code,
                'comment' => $v->comment ?: '-',
                'synced_to_radius' => (bool) $v->synced_to_radius,
                'status_type' => $statusType,
                'status_label' => $statusLabel,
                'is_used' => $statusType !== 'unused' || isset($firstLoginMap[$key]),
            ];
        }

        $users = array_merge($users, $externalRows);

        $batches = Voucher::query()
            ->selectRaw('batch_code, comment, profile, COUNT(*) as total, SUM(CASE WHEN synced_to_radius = 1 THEN 1 ELSE 0 END) as synced_count, MAX(created_at) as created_at')
            ->groupBy('batch_code', 'comment', 'profile')
            ->orderByDesc('created_at')
            ->limit(250)
            ->get();

        $packages = ServicePackage::query()
            ->where('service_type', 'hotspot')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'rate_limit', 'validity', 'price', 'selling_price']);

        $templates = VoucherTemplate::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get(['id', 'name', 'slug', 'type', 'is_default']);

        $routers = Router::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get(['id', 'name', 'host']);

        return Inertia::render('Radius/Users', [
            'users' => $users,
            'batches' => $batches,
            'packages' => $packages,
            'templates' => $templates,
            'routers' => $routers,
            'branding' => AppSetting::branding(),
            'radiusConnected' => $radiusConnected,
            'radiusError' => $radiusError,
            'filters' => [
                'batch' => $batch,
                'profile' => $profileFilter,
                'search' => $search,
            ],
        ]);
    }

    /**
     * Add a single RADIUS user manually (+ Add User modal).
     */
    public function storeSingle(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:120'],
            'profile' => ['nullable', 'string', 'max:120'],
            'comment' => ['nullable', 'string', 'max:200'],
        ]);

        $uname = trim($validated['username']);
        $upass = trim($validated['password']);
        $profileName = trim((string) ($validated['profile'] ?? ''));

        $package = $profileName !== ''
            ? ServicePackage::query()->where('name', $profileName)->first()
            : null;

        $voucher = Voucher::updateOrCreate(
            ['username' => $uname],
            [
                'service_package_id' => $package?->id,
                'batch_code' => 'MANUAL-'.now()->format('ymd'),
                'password' => $upass,
                'user_mode' => $uname === $upass ? 'vc' : 'up',
                'profile' => $profileName ?: ($package?->name ?: 'default'),
                'validity' => $package?->validity ?: null,
                'rate_limit' => $package?->rate_limit ?: null,
                'price' => (float) ($package?->selling_price ?? $package?->price ?? 0),
                'comment' => trim((string) ($validated['comment'] ?? '')) ?: null,
                'synced_to_radius' => false,
            ]
        );

        try {
            $this->pushVoucherToRadius($voucher);
            $voucher->update(['synced_to_radius' => true]);

            return redirect()
                ->route('radius.users')
                ->with('success', "RADIUS user \"{$uname}\" berhasil ditambahkan.");
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.users')
                ->with('warning', "User \"{$uname}\" tersimpan lokal, namun gagal sync ke FreeRADIUS: {$e->getMessage()}");
        }
    }

    /**
     * Update an existing tracked RADIUS user / voucher and sync changes to FreeRADIUS.
     */
    public function update(Request $request, Voucher $voucher): RedirectResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:120'],
            'profile' => ['nullable', 'string', 'max:120'],
            'comment' => ['nullable', 'string', 'max:200'],
        ]);

        $oldUsername = $voucher->username;
        $newUsername = trim($validated['username']);
        $newPassword = trim($validated['password']);
        $profileName = trim((string) ($validated['profile'] ?? ''));

        if ($newUsername !== $oldUsername && Voucher::query()->where('username', $newUsername)->where('id', '!=', $voucher->id)->exists()) {
            return redirect()
                ->back()
                ->withErrors(['username' => "Username \"{$newUsername}\" sudah digunakan oleh user lain."]);
        }

        $package = $profileName !== ''
            ? ServicePackage::query()->where('name', $profileName)->first()
            : null;

        $profileChanged = ($profileName ?: 'default') !== ($voucher->profile ?: 'default');

        $voucher->update([
            'username' => $newUsername,
            'password' => $newPassword,
            'user_mode' => $newUsername === $newPassword ? 'vc' : 'up',
            'service_package_id' => $package?->id ?? ($profileName === '' ? null : $voucher->service_package_id),
            'profile' => $profileName !== '' ? $profileName : 'default',
            'validity' => $profileChanged ? ($package?->validity ?: null) : ($package?->validity ?? $voucher->validity),
            'rate_limit' => $profileChanged ? ($package?->rate_limit ?: null) : ($package?->rate_limit ?? $voucher->rate_limit),
            'price' => $package ? (float) ($package->selling_price ?? $package->price ?? 0) : $voucher->price,
            'comment' => trim((string) ($validated['comment'] ?? '')) ?: null,
            'synced_to_radius' => false,
        ]);

        try {
            $this->migrateRadiusUsernameIfChanged($oldUsername, $newUsername);
            $this->pushVoucherToRadius($voucher->fresh());
            $voucher->update(['synced_to_radius' => true]);

            return redirect()
                ->back()
                ->with('success', "RADIUS user \"{$newUsername}\" berhasil diperbarui.");
        } catch (Throwable $e) {
            return redirect()
                ->back()
                ->with('warning', "User \"{$newUsername}\" diperbarui lokal, namun gagal sync ke FreeRADIUS: {$e->getMessage()}");
        }
    }

    /**
     * Update an external FreeRADIUS-only user (not yet tracked in local vouchers table).
     */
    public function updateByUsername(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'original_username' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:120'],
            'profile' => ['nullable', 'string', 'max:120'],
            'comment' => ['nullable', 'string', 'max:200'],
        ]);

        $oldUsername = trim($validated['original_username']);
        $newUsername = trim($validated['username']);
        $newPassword = trim($validated['password']);
        $profileName = trim((string) ($validated['profile'] ?? ''));

        $package = $profileName !== ''
            ? ServicePackage::query()->where('name', $profileName)->first()
            : null;

        try {
            $this->migrateRadiusUsernameIfChanged($oldUsername, $newUsername);

            Radcheck::updateOrCreate(
                ['username' => $newUsername, 'attribute' => 'Cleartext-Password'],
                ['op' => ':=', 'value' => $newPassword]
            );

            Radusergroup::query()->where('username', $newUsername)->delete();
            if ($profileName !== '') {
                Radusergroup::create([
                    'username' => $newUsername,
                    'groupname' => $profileName,
                    'priority' => 1,
                ]);
            }

            if ($package && ! empty($package->rate_limit)) {
                Radreply::updateOrCreate(
                    ['username' => $newUsername, 'attribute' => 'Mikrotik-Rate-Limit'],
                    ['op' => ':=', 'value' => $package->rate_limit]
                );
            } else {
                Radreply::query()
                    ->where('username', $newUsername)
                    ->where('attribute', 'Mikrotik-Rate-Limit')
                    ->delete();
            }

            return redirect()
                ->back()
                ->with('success', "RADIUS user \"{$newUsername}\" berhasil diperbarui di FreeRADIUS.");
        } catch (Throwable $e) {
            return redirect()
                ->back()
                ->with('error', "Gagal memperbarui user \"{$newUsername}\" di FreeRADIUS: {$e->getMessage()}");
        }
    }

    /**
     * Generate batch RADIUS vouchers (Generate Vouchers modal).
     */
    public function generate(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'qty' => ['required', 'integer', 'min:1', 'max:500'],
            'user_mode' => ['required', 'in:vc,up'],
            'prefix' => ['nullable', 'string', 'max:16'],
            'length' => ['required', 'integer', 'min:4', 'max:12'],
            'charset' => ['required', 'in:alnum,num,lower,upper'],
            'router_id' => ['nullable', 'integer', 'exists:routers,id'],
            'service_package_id' => ['nullable', 'integer', 'exists:service_packages,id'],
            'profile' => ['nullable', 'string', 'max:120'],
            'validity' => ['nullable', 'string', 'max:32'],
            'time_limit' => ['nullable', 'string', 'max:32'],
            'data_limit' => ['nullable', 'string', 'max:32'],
            'rate_limit' => ['nullable', 'string', 'max:160'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'comment' => ['nullable', 'string', 'max:200'],
        ]);

        $package = ! empty($validated['service_package_id'])
            ? ServicePackage::find($validated['service_package_id'])
            : (! empty($validated['profile'])
                ? ServicePackage::query()->where('name', $validated['profile'])->first()
                : null);

        $profile = trim((string) ($validated['profile'] ?? '')) ?: ($package?->name ?: 'default');
        $validity = trim((string) ($validated['validity'] ?? '')) ?: ($package?->validity ?: '1d');
        $rateLimit = trim((string) ($validated['rate_limit'] ?? '')) ?: ($package?->rate_limit ?: null);
        $price = isset($validated['price']) && $validated['price'] !== null
            ? (float) $validated['price']
            : (float) ($package?->selling_price ?? $package?->price ?? 0);
        $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($validated['prefix'] ?? '')) ?? '';
        $customComment = preg_replace('/[^A-Za-z0-9._ -]/', '', trim((string) ($validated['comment'] ?? ''))) ?? '';
        $batchCode = $validated['user_mode'].'-'.random_int(100, 999).'-'.now()->format('m.d.y').($customComment !== '' ? '-'.Str::slug($customComment) : '');
        $comment = $customComment !== '' ? $customComment : $batchCode;

        // Preload existing usernames in 1 query to avoid N+1 existence checks inside loop
        $existingQuery = Voucher::query()->select('username');
        if ($prefix !== '') {
            $existingQuery->where('username', 'like', $prefix.'%');
        }
        $usedUsernames = array_fill_keys($existingQuery->pluck('username')->all(), true);

        $now = now();
        $rowsToInsert = [];
        $generatedUsernames = [];

        for ($i = 0; $i < (int) $validated['qty']; $i++) {
            do {
                $code = $prefix.$this->randomCode((int) $validated['length'], $validated['charset']);
            } while (isset($usedUsernames[$code]));

            $usedUsernames[$code] = true;
            $generatedUsernames[] = $code;
            $password = $validated['user_mode'] === 'vc'
                ? $code
                : $this->randomCode(max(4, min(8, (int) $validated['length'])), $validated['charset']);

            $rowsToInsert[] = [
                'router_id' => $validated['router_id'] ?? null,
                'service_package_id' => $package?->id,
                'batch_code' => $batchCode,
                'username' => $code,
                'password' => $password,
                'user_mode' => $validated['user_mode'],
                'profile' => $profile,
                'validity' => $validity,
                'time_limit' => $validated['time_limit'] ?? null,
                'data_limit' => $validated['data_limit'] ?? null,
                'rate_limit' => $rateLimit,
                'price' => $price,
                'comment' => $comment,
                'synced_to_radius' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // Bulk insert generated vouchers into local DB
        foreach (array_chunk($rowsToInsert, 500) as $chunk) {
            Voucher::insert($chunk);
        }

        // Bulk sync generated vouchers to FreeRADIUS database (`radius` connection)
        $syncedCount = 0;
        $radiusError = null;

        try {
            $this->pushVouchersBatchToRadius($rowsToInsert);
            foreach (array_chunk($generatedUsernames, 500) as $uChunk) {
                Voucher::query()
                    ->where('batch_code', $batchCode)
                    ->whereIn('username', $uChunk)
                    ->update(['synced_to_radius' => true]);
            }
            $syncedCount = count($rowsToInsert);
        } catch (Throwable $e) {
            $radiusError = $e->getMessage();
        }

        $redirect = redirect()->route('radius.users', ['batch' => $batchCode]);

        if ($radiusError) {
            return $redirect->with(
                'warning',
                sprintf(
                    '%d voucher dibuat (batch %s), namun sinkronisasi ke database FreeRADIUS gagal (%s).',
                    count($rowsToInsert),
                    $batchCode,
                    $radiusError
                )
            );
        }

        return $redirect->with(
            'success',
            sprintf('%d voucher RADIUS berhasil digenerate (Batch: %s).', $syncedCount, $batchCode)
        );
    }

    /**
     * Compute wall-clock Expiration from first radacct login and remove expired users (Check Expired button).
     */
    public function checkExpired(): RedirectResponse
    {
        $marked = 0;
        $removed = 0;
        $kicked = 0;

        try {
            $profiles = ServicePackage::query()->get()->keyBy('name');
            $vouchers = Voucher::query()->get();

            if ($vouchers->isEmpty()) {
                return redirect()
                    ->route('radius.users')
                    ->with('success', 'Tidak ada user expired saat ini.');
            }

            $allUsernames = $vouchers->pluck('username')->unique()->values()->all();

            // 1. Preload all existing Expiration attributes in bulk (no N+1)
            $expMap = [];
            foreach (array_chunk($allUsernames, 500) as $uChunk) {
                $expRows = Radcheck::query()
                    ->where('attribute', 'Expiration')
                    ->whereIn('username', $uChunk)
                    ->get(['username', 'value']);

                foreach ($expRows as $er) {
                    $expMap[strtolower((string) $er->username)] = trim((string) $er->value);
                }
            }

            // 2. Preload login timestamps only for vouchers missing Expiration in bulk (no N+1)
            $needLoginCheck = [];
            foreach ($vouchers as $voucher) {
                $key = strtolower($voucher->username);
                if (! isset($expMap[$key]) || $expMap[$key] === '') {
                    $needLoginCheck[] = $voucher->username;
                }
            }
            $needLoginCheck = array_values(array_unique($needLoginCheck));

            $loginTimesByUser = [];
            if (! empty($needLoginCheck)) {
                foreach (array_chunk($needLoginCheck, 500) as $uChunk) {
                    $acctRows = Radacct::query()
                        ->whereIn('username', $uChunk)
                        ->whereNotNull('acctstarttime')
                        ->orderBy('acctstarttime')
                        ->get(['username', 'acctstarttime']);

                    foreach ($acctRows as $ar) {
                        $loginTimesByUser[strtolower((string) $ar->username)][] = $ar->acctstarttime;
                    }
                }
            }

            // 3. Evaluate all vouchers in memory (zero DB queries inside loop)
            $newExpirations = [];
            $expiredUsernames = [];
            $expiredIds = [];

            foreach ($vouchers as $voucher) {
                $profile = $profiles->get($voucher->profile);
                $expireMode = $profile?->expire_mode ?: 'rem';
                if (in_array($expireMode, ['unlimited', 'none'], true)) {
                    continue;
                }
                $validity = $voucher->validity ?: $profile?->validity;
                $validSeconds = RadiusStatusService::validityToSeconds($validity);

                if ($validSeconds <= 0) {
                    continue;
                }

                $key = strtolower($voucher->username);
                $expireAt = null;
                $needsMark = false;

                if (isset($expMap[$key]) && $expMap[$key] !== '') {
                    try {
                        $expireAt = Carbon::parse($expMap[$key]);
                    } catch (Throwable) {
                        $expireAt = null;
                    }
                } elseif (! empty($loginTimesByUser[$key])) {
                    $threshold = $voucher->created_at ? $voucher->created_at->copy()->subSeconds(5) : null;
                    $firstLogin = null;
                    foreach ($loginTimesByUser[$key] as $ts) {
                        try {
                            $parsed = Carbon::parse($ts);
                            if (! $threshold || $parsed->greaterThanOrEqualTo($threshold)) {
                                $firstLogin = $parsed;
                                break;
                            }
                        } catch (Throwable) {
                            continue;
                        }
                    }

                    if ($firstLogin) {
                        $expireAt = $firstLogin->copy()->addSeconds($validSeconds);
                        $needsMark = true;
                    }
                }

                if ($expireAt && $expireAt->isPast() && $expireMode === 'rem') {
                    $expiredUsernames[] = $voucher->username;
                    $expiredIds[] = $voucher->id;
                } elseif ($needsMark && $expireAt) {
                    $newExpirations[] = [
                        'username' => $voucher->username,
                        'attribute' => 'Expiration',
                        'op' => ':=',
                        'value' => $expireAt->format('d M Y H:i:s'),
                    ];
                }
            }

            // 4. Bulk insert newly computed Expiration attributes
            if (! empty($newExpirations)) {
                foreach (array_chunk($newExpirations, 500) as $chunk) {
                    Radcheck::insert($chunk);
                }
                $marked = count($newExpirations);
            }

            // 5. Bulk delete expired users from FreeRADIUS + local DB, and kick only online sessions
            if (! empty($expiredUsernames)) {
                $onlineExpired = [];
                foreach (array_chunk($expiredUsernames, 500) as $uChunk) {
                    $onlineRows = Radacct::query()
                        ->whereNull('acctstoptime')
                        ->whereIn('username', $uChunk)
                        ->pluck('username')
                        ->all();
                    $onlineExpired = array_merge($onlineExpired, $onlineRows);

                    Radcheck::query()->whereIn('username', $uChunk)->delete();
                    Radreply::query()->whereIn('username', $uChunk)->delete();
                    Radusergroup::query()->whereIn('username', $uChunk)->delete();
                }

                foreach (array_chunk($expiredIds, 500) as $idChunk) {
                    Voucher::query()->whereIn('id', $idChunk)->delete();
                }

                $removed = count($expiredIds);
                $onlineExpired = array_values(array_unique($onlineExpired));

                if (! empty($onlineExpired)) {
                    $router = Router::query()->where('is_active', true)->first();
                    if ($router) {
                        try {
                            $mtService = MikrotikService::fromRouter($router);
                            foreach ($onlineExpired as $onlineUser) {
                                $kickRes = $mtService->kickActiveSession((string) $onlineUser);
                                if (! empty($kickRes['kicked'])) {
                                    $kicked++;
                                }
                            }
                        } catch (Throwable) {
                            // Router offline — still removed from RADIUS
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.users')
                ->with('error', 'Check Expired gagal karena database FreeRADIUS tidak dapat dihubungi: '.$e->getMessage());
        }

        if ($removed > 0) {
            return redirect()
                ->route('radius.users')
                ->with('success', "Pembersihan selesai: {$removed} user expired dihapus" . ($kicked > 0 ? " ({$kicked} sesi aktif diputus di MikroTik)." : '.'));
        }

        return redirect()
            ->route('radius.users')
            ->with('success', 'Tidak ada user expired saat ini.' . ($marked > 0 ? " ({$marked} user aktif ditandai waktu expired-nya.)" : ''));
    }

    /**
     * Export filtered users/vouchers as CSV download (CSV button).
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        $batch = trim((string) $request->query('batch', ''));
        $profile = trim((string) $request->query('profile', ''));

        $query = Voucher::query()->orderBy('id');
        if ($batch !== '') {
            $query->where(fn ($q) => $q->where('batch_code', $batch)->orWhere('comment', $batch));
        }
        if ($profile !== '') {
            $query->where('profile', $profile);
        }

        $rows = $query->get();
        $filename = 'radius-users-'.($batch ? Str::slug($batch) : now()->format('Ymd-His')).'.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['No', 'Username', 'Password', 'Profile', 'Validity', 'Rate Limit', 'Price', 'Batch', 'Comment']);
            foreach ($rows as $idx => $v) {
                fputcsv($out, [
                    $idx + 1,
                    $this->csvSafe($v->username),
                    $this->csvSafe($v->password),
                    $this->csvSafe($v->profile),
                    $this->csvSafe($v->validity),
                    $this->csvSafe($v->rate_limit),
                    $v->price,
                    $this->csvSafe($v->batch_code),
                    $this->csvSafe($v->comment),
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

    public function syncRadius(Request $request): RedirectResponse
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $batch = trim((string) $request->input('batch', ''));

        $query = Voucher::query()->where('synced_to_radius', false);
        if ($batch !== '') {
            $query->where('batch_code', $batch);
        }

        $vouchers = $query->get();
        if ($vouchers->isEmpty()) {
            return redirect()
                ->route('radius.users', $batch ? ['batch' => $batch] : [])
                ->with('success', 'Semua user sudah tersinkronisasi ke FreeRADIUS.');
        }

        $synced = 0;

        try {
            $this->pushVouchersBatchToRadius($vouchers);
            $ids = $vouchers->pluck('id')->all();
            foreach (array_chunk($ids, 500) as $idChunk) {
                Voucher::query()->whereIn('id', $idChunk)->update(['synced_to_radius' => true]);
            }
            $synced = count($ids);
        } catch (Throwable $e) {
            return redirect()
                ->route('radius.users', $batch ? ['batch' => $batch] : [])
                ->with('error', "Gagal menyinkronkan ke database FreeRADIUS (`radius`): {$e->getMessage()}");
        }

        return redirect()
            ->route('radius.users', $batch ? ['batch' => $batch] : [])
            ->with('success', "{$synced} user berhasil disinkronkan ke FreeRADIUS.");
    }

    /**
     * Fetch Hotspot users directly from a MikroTik router (/ip/hotspot/user/print) for preview before importing.
     */
    public function previewMikrotikImport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'router_id' => ['required', 'integer', 'exists:routers,id'],
        ]);

        $router = Router::query()->findOrFail($validated['router_id']);

        try {
            $mtUsers = MikrotikService::fromRouter($router, maxTimeout: 20)->getHotspotUsers();
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => 'Gagal membaca user Hotspot dari MikroTik: '.$e->getMessage(),
                'users' => [],
            ], 422);
        }

        // Cross-check existing usernames in vouchers & pppoe_users (case-insensitive)
        $existingMap = [];
        foreach (Voucher::query()->pluck('username')->all() as $u) {
            $existingMap[strtolower((string) $u)] = true;
        }
        foreach (PppoeUser::query()->pluck('username')->all() as $u) {
            $existingMap[strtolower((string) $u)] = true;
        }

        $profilesSet = [];
        $commentsSet = [];
        $enriched = [];

        foreach ($mtUsers as $u) {
            $uname = (string) ($u['username'] ?? '');
            $prof = (string) ($u['profile'] ?? 'default');
            $comm = (string) ($u['comment'] ?? '');
            $profilesSet[$prof] = true;
            if ($comm !== '') {
                $commentsSet[$comm] = true;
            }

            $enriched[] = [
                ...$u,
                'already_exists' => isset($existingMap[strtolower($uname)]),
            ];
        }

        ksort($profilesSet);
        ksort($commentsSet);

        return response()->json([
            'ok' => true,
            'router' => [
                'id' => $router->id,
                'name' => $router->name,
                'host' => $router->host,
            ],
            'total' => count($enriched),
            'profiles' => array_keys($profilesSet),
            'comments' => array_keys($commentsSet),
            'users' => $enriched,
        ]);
    }

    /**
     * Import selected Hotspot users fetched from MikroTik into local vouchers + FreeRADIUS.
     * Supports unlimited users (chunked bulk insert/sync) and per-MikroTik-profile -> RADIUS profile mapping.
     */
    public function importFromMikrotik(Request $request): RedirectResponse
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $validated = $request->validate([
            'router_id' => ['required', 'integer', 'exists:routers,id'],
            'service_package_id' => ['nullable', 'integer', 'exists:service_packages,id'],
            'profile' => ['nullable', 'string', 'max:100'],
            'profile_map' => ['nullable', 'array'],
            'profile_map.*' => ['nullable', 'integer', 'exists:service_packages,id'],
            'batch_label' => ['nullable', 'string', 'max:80'],
            'skip_existing' => ['boolean'],
            'remove_from_mikrotik' => ['boolean'],
            'users' => ['required', 'array', 'min:1'],
            'users.*.mikrotik_id' => ['nullable', 'string', 'max:64'],
            'users.*.username' => ['required', 'string', 'max:100'],
            'users.*.password' => ['nullable', 'string', 'max:100'],
            'users.*.mt_profile' => ['nullable', 'string', 'max:100'],
            'users.*.comment' => ['nullable', 'string', 'max:120'],
            'users.*.limit_uptime' => ['nullable', 'string', 'max:60'],
        ]);

        $router = Router::query()->findOrFail($validated['router_id']);

        // Preload all Hotspot ServicePackages once (zero N+1 even for 10,000+ imported users)
        $allPackagesById = ServicePackage::query()->get()->keyBy('id');
        $fallbackPackage = ! empty($validated['service_package_id'])
            ? $allPackagesById->get((int) $validated['service_package_id'])
            : (! empty($validated['profile'])
                ? ServicePackage::query()->where('name', trim((string) $validated['profile']))->first()
                : null);

        $fallbackProfileName = $fallbackPackage?->name ?? trim((string) ($validated['profile'] ?? 'default'));
        $profileMap = is_array($validated['profile_map'] ?? null) ? $validated['profile_map'] : [];

        $skipExisting = (bool) ($validated['skip_existing'] ?? true);
        $removeFromMikrotik = (bool) ($validated['remove_from_mikrotik'] ?? false);

        $existingVouchers = [];
        foreach (Voucher::query()->pluck('username')->all() as $u) {
            $existingVouchers[strtolower((string) $u)] = true;
        }
        $existingPppoe = [];
        foreach (PppoeUser::query()->pluck('username')->all() as $u) {
            $existingPppoe[strtolower((string) $u)] = true;
        }

        $routerSlug = Str::slug($router->name, '-') ?: 'mt';
        $batchCode = 'IMP-'.Str::upper(substr($routerSlug, 0, 8)).'-'.now()->format('mdHis');
        $defaultComment = trim((string) ($validated['batch_label'] ?? '')) ?: ("Import-{$router->name}-".now()->format('d/m'));

        $now = now();
        $rowsToInsert = [];
        $usernamesToOverwrite = [];
        $importedUsernames = [];
        $importedMikrotikIds = [];
        $seenInPayload = [];
        $skippedCount = 0;

        foreach ($validated['users'] as $item) {
            $uname = trim((string) ($item['username'] ?? ''));
            if ($uname === '') {
                continue;
            }
            $key = strtolower($uname);

            // Prevent duplicate username inside the same payload or colliding with PPPoE
            if (isset($seenInPayload[$key]) || isset($existingPppoe[$key])) {
                $skippedCount++;
                continue;
            }
            $seenInPayload[$key] = true;

            if (isset($existingVouchers[$key])) {
                if ($skipExisting) {
                    $skippedCount++;
                    continue;
                }
                $usernamesToOverwrite[] = $uname;
            }

            // Resolve mapped RADIUS ServicePackage for this user's MikroTik profile
            $mtProf = trim((string) ($item['mt_profile'] ?? ''));
            $mappedPkgId = ($mtProf !== '' && ! empty($profileMap[$mtProf]))
                ? (int) $profileMap[$mtProf]
                : null;
            $pkg = ($mappedPkgId !== null ? $allPackagesById->get($mappedPkgId) : null) ?? $fallbackPackage;

            $profileName = $pkg?->name ?? ($fallbackProfileName !== '' ? $fallbackProfileName : 'default');
            $validity = $pkg?->validity;
            $rateLimit = $pkg?->rate_limit;
            $price = (float) ($pkg?->selling_price ?? $pkg?->price ?? 0);

            $rawPass = (string) ($item['password'] ?? '');
            $pass = $rawPass !== '' ? $rawPass : $uname;
            $userMode = ($rawPass === '' || $rawPass === $uname) ? 'vc' : 'up';
            $itemComment = trim((string) ($item['comment'] ?? '')) ?: $defaultComment;

            $rowsToInsert[] = [
                'router_id' => $router->id,
                'service_package_id' => $pkg?->id,
                'batch_code' => $batchCode,
                'username' => $uname,
                'password' => $pass,
                'user_mode' => $userMode,
                'profile' => $profileName,
                'validity' => $validity,
                'time_limit' => ! empty($item['limit_uptime']) ? trim((string) $item['limit_uptime']) : null,
                'data_limit' => null,
                'rate_limit' => $rateLimit,
                'price' => $price,
                'comment' => $itemComment,
                'synced_to_radius' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $importedUsernames[] = $uname;
            if (! empty($item['mikrotik_id'])) {
                $importedMikrotikIds[] = (string) $item['mikrotik_id'];
            }
        }

        if (empty($rowsToInsert)) {
            return redirect()
                ->route('radius.users')
                ->with('warning', "Tidak ada user baru yang diimpor ({$skippedCount} dilewati karena sudah ada).");
        }

        // Bulk delete overwritten local rows in chunks (zero N+1)
        if (! empty($usernamesToOverwrite)) {
            foreach (array_chunk($usernamesToOverwrite, 500) as $oChunk) {
                Voucher::query()->whereIn('username', $oChunk)->delete();
            }
        }

        foreach (array_chunk($rowsToInsert, 500) as $chunk) {
            Voucher::insert($chunk);
        }

        $syncedCount = 0;
        $warnings = [];

        try {
            $this->pushVouchersBatchToRadius($rowsToInsert);
            foreach (array_chunk($importedUsernames, 500) as $uChunk) {
                Voucher::query()
                    ->where('batch_code', $batchCode)
                    ->whereIn('username', $uChunk)
                    ->update(['synced_to_radius' => true]);
            }
            $syncedCount = count($rowsToInsert);
        } catch (Throwable $e) {
            $warnings[] = 'sinkronisasi ke FreeRADIUS gagal ('.$e->getMessage().')';
        }

        $removedFromMt = 0;
        if ($removeFromMikrotik && ! empty($importedMikrotikIds) && ! app()->runningUnitTests()) {
            try {
                $removedFromMt = MikrotikService::fromRouter($router, maxTimeout: 60)
                    ->removeHotspotUsers($importedMikrotikIds);
            } catch (Throwable $e) {
                $warnings[] = 'gagal menghapus user lokal di MikroTik ('.$e->getMessage().')';
            }
        }

        $parts = [count($rowsToInsert)." user Hotspot dari {$router->name} berhasil diimpor (Batch: {$batchCode})"];
        if ($syncedCount > 0) {
            $parts[] = "{$syncedCount} tersinkron ke FreeRADIUS";
        }
        if ($skippedCount > 0) {
            $parts[] = "{$skippedCount} duplikat dilewati";
        }
        if ($removedFromMt > 0) {
            $parts[] = "{$removedFromMt} user lokal dihapus dari MikroTik";
        }

        $summary = implode(', ', $parts).'.';
        $redirect = redirect()->route('radius.users', ['batch' => $batchCode]);

        if (! empty($warnings)) {
            return $redirect->with('warning', $summary.' Catatan: '.implode('; ', $warnings));
        }

        return $redirect->with('success', $summary);
    }

    /**
     * Bulk update RADIUS profile for Hotspot users filtered by Comment/Batch or existing Profile,
     * and sync all affected users to FreeRADIUS in chunks.
     */
    public function bulkUpdateProfile(Request $request): RedirectResponse
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $validated = $request->validate([
            'mode' => ['required', 'in:comment,profile'],
            'source_comments' => ['required_if:mode,comment', 'array', 'min:1'],
            'source_comments.*' => ['string', 'max:200'],
            'source_profiles' => ['required_if:mode,profile', 'array', 'min:1'],
            'source_profiles.*' => ['string', 'max:120'],
            'target_package_id' => ['required', 'integer', 'exists:service_packages,id'],
            'only_unused' => ['boolean'],
        ]);

        $targetPackage = ServicePackage::query()
            ->where('service_type', 'hotspot')
            ->find($validated['target_package_id']);

        if (! $targetPackage) {
            return redirect()
                ->back()
                ->withErrors(['target_package_id' => 'Profile tujuan harus berupa Profile Hotspot yang valid.']);
        }

        $mode = $validated['mode'];
        $query = Voucher::query();

        if ($mode === 'comment') {
            $rawValues = array_values(array_unique(array_map(static fn ($v) => trim((string) $v), $validated['source_comments'] ?? [])));
            $includeEmpty = in_array('__empty__', $rawValues, true) || in_array('', $rawValues, true);
            $nonEmpty = array_values(array_filter($rawValues, static fn ($v) => $v !== '' && $v !== '__empty__'));

            if (empty($nonEmpty) && ! $includeEmpty) {
                return redirect()->back()->with('warning', 'Pilih minimal 1 comment untuk diubah.');
            }

            $query->where(function ($q) use ($nonEmpty, $includeEmpty) {
                if (! empty($nonEmpty)) {
                    $q->whereIn('comment', $nonEmpty)
                        ->orWhereIn('batch_code', $nonEmpty);
                }
                if ($includeEmpty) {
                    if (! empty($nonEmpty)) {
                        $q->orWhereNull('comment')->orWhere('comment', '');
                    } else {
                        $q->whereNull('comment')->orWhere('comment', '');
                    }
                }
            });
        } else {
            $rawValues = array_values(array_unique(array_map(static fn ($v) => trim((string) $v), $validated['source_profiles'] ?? [])));
            $includeEmpty = in_array('__empty__', $rawValues, true) || in_array('', $rawValues, true);
            $nonEmpty = array_values(array_filter($rawValues, static fn ($v) => $v !== '' && $v !== '__empty__'));

            if (empty($nonEmpty) && ! $includeEmpty) {
                return redirect()->back()->with('warning', 'Pilih minimal 1 profile lama untuk diubah.');
            }

            $query->where(function ($q) use ($nonEmpty, $includeEmpty) {
                if (! empty($nonEmpty)) {
                    $q->whereIn('profile', $nonEmpty);
                }
                if ($includeEmpty) {
                    if (! empty($nonEmpty)) {
                        $q->orWhereNull('profile')->orWhere('profile', '');
                    } else {
                        $q->whereNull('profile')->orWhere('profile', '');
                    }
                }
            });
        }

        $vouchers = $query->get(['id', 'username', 'password', 'created_at']);

        if (! empty($validated['only_unused']) && $vouchers->isNotEmpty()) {
            $usedMap = $this->detectUsedUsernames($vouchers);
            $vouchers = $vouchers
                ->filter(fn (Voucher $v) => ! isset($usedMap[strtolower($v->username)]))
                ->values();
        }

        if ($vouchers->isEmpty()) {
            return redirect()
                ->back()
                ->with('warning', 'Tidak ada user Hotspot yang cocok dengan kriteria yang dipilih.');
        }

        $ids = $vouchers->pluck('id')->all();
        $newPrice = (float) ($targetPackage->selling_price ?? $targetPackage->price ?? 0);

        foreach (array_chunk($ids, 500) as $idChunk) {
            Voucher::query()
                ->whereIn('id', $idChunk)
                ->update([
                    'service_package_id' => $targetPackage->id,
                    'profile' => $targetPackage->name,
                    'validity' => $targetPackage->validity ?: null,
                    'rate_limit' => $targetPackage->rate_limit ?: null,
                    'price' => $newPrice,
                    'synced_to_radius' => false,
                ]);
        }

        $syncPayload = [];
        foreach ($vouchers as $v) {
            $syncPayload[] = [
                'username' => $v->username,
                'password' => $v->password,
                'profile' => $targetPackage->name,
                'rate_limit' => $targetPackage->rate_limit ?: '',
            ];
        }

        $totalUpdated = count($ids);
        $scopeLabel = $mode === 'comment' ? 'comment' : 'profile';

        try {
            $this->pushVouchersBatchToRadius($syncPayload);
            foreach (array_chunk($ids, 500) as $idChunk) {
                Voucher::query()
                    ->whereIn('id', $idChunk)
                    ->update(['synced_to_radius' => true]);
            }

            return redirect()
                ->back()
                ->with('success', "Profile {$totalUpdated} user (berdasarkan {$scopeLabel}) berhasil diubah ke \"{$targetPackage->name}\" dan disinkronkan ke FreeRADIUS.");
        } catch (Throwable $e) {
            return redirect()
                ->back()
                ->with('warning', "Profile {$totalUpdated} user diubah lokal ke \"{$targetPackage->name}\", namun gagal sync ke FreeRADIUS: {$e->getMessage()}");
        }
    }

    public function print(Request $request): View
    {
        $idsParam = trim((string) $request->query('ids', ''));
        $usernameParam = trim((string) $request->query('username', ''));
        $batch = trim((string) $request->query('batch', ''));
        $templateSlug = trim((string) $request->query('template', ''));
        $showQr = $request->query('qr', '1') !== '0';
        $autoPrint = $request->query('autoprint', '1') !== '0';

        $templates = VoucherTemplate::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        $activeTemplate = $templateSlug !== ''
            ? ($templates->firstWhere('slug', $templateSlug) ?? $templates->first())
            : ($templates->firstWhere('is_default', true) ?? $templates->first());

        $defaultLogo = HotspotLogo::query()
            ->orderByDesc('is_default')
            ->latest()
            ->first();

        $branding = AppSetting::branding();
        $printError = null;
        $skippedUsedCount = 0;
        $vouchers = collect();

        // Enforce mandatory batch selection (unless printing a specific single username or explicit IDs)
        if ($batch === '' && $usernameParam === '' && $idsParam === '') {
            $printError = 'Silakan pilih salah satu Comment / Batch terlebih dahulu sebelum mencetak voucher.';
        } else {
            $query = Voucher::query()->orderBy('id');

            if ($idsParam !== '') {
                $ids = array_values(array_filter(array_map('intval', explode(',', $idsParam))));
                $query->whereIn('id', $ids);
            } elseif ($usernameParam !== '') {
                $query->where('username', $usernameParam);
            } else {
                $query->where(fn ($q) => $q->where('batch_code', $batch)->orWhere('comment', $batch));
            }

            $candidates = $query->get();

            // Exclude vouchers that have already been used (logged in via radacct or marked with Expiration in radcheck)
            $usedMap = $this->detectUsedUsernames($candidates);

            $vouchers = $candidates->filter(function (Voucher $v) use ($usedMap, &$skippedUsedCount): bool {
                if (isset($usedMap[strtolower($v->username)])) {
                    $skippedUsedCount++;

                    return false;
                }

                return true;
            })->values();

            if ($candidates->isEmpty()) {
                $printError = 'Tidak ada voucher yang ditemukan pada batch tersebut.';
            } elseif ($vouchers->isEmpty() && $skippedUsedCount > 0) {
                $printError = $usernameParam !== ''
                    ? "Voucher \"{$usernameParam}\" sudah terpakai dan tidak boleh dicetak ulang."
                    : "Semua voucher ({$skippedUsedCount}) pada batch ini sudah terpakai sehingga tidak boleh dicetak.";
            }
        }

        if ($vouchers->isNotEmpty()) {
            foreach (array_chunk($vouchers->pluck('id')->all(), 500) as $idChunk) {
                Voucher::query()
                    ->whereIn('id', $idChunk)
                    ->update(['printed_at' => now()]);
            }
        }

        $templateHtml = $activeTemplate?->html_content ?? '';
        $renderedCards = [];

        foreach ($vouchers as $index => $voucher) {
            $renderedCards[] = VoucherRenderer::render(
                templateHtml: $templateHtml,
                voucher: $voucher,
                branding: $branding,
                logoUrl: $defaultLogo?->url,
                showQr: $showQr,
                num: $index + 1,
            );
        }

        return view('vouchers.print', [
            'renderedCards' => $renderedCards,
            'templates' => $templates,
            'activeTemplate' => $activeTemplate,
            'safeTemplateCss' => TemplateSanitizer::sanitizeCss($activeTemplate?->css_content ?? ''),
            'branding' => $branding,
            'showQr' => $showQr,
            'autoPrint' => $autoPrint && $printError === null && count($renderedCards) > 0,
            'batchLabel' => $batch ?: ($usernameParam ?: 'Pilih Batch'),
            'printError' => $printError,
            'skippedUsedCount' => $skippedUsedCount,
        ]);
    }

    /**
     * Detect which vouchers have already been used in FreeRADIUS (radacct login history or radcheck Expiration).
     *
     * @param  \Illuminate\Support\Collection<int, Voucher>  $vouchers
     * @return array<string, bool>
     */
    private function detectUsedUsernames($vouchers): array
    {
        if ($vouchers->isEmpty()) {
            return [];
        }

        $used = [];
        $usernames = $vouchers->pluck('username')->unique()->values()->all();
        $createdMap = [];
        foreach ($vouchers as $v) {
            $createdMap[strtolower($v->username)] = $v->created_at;
        }

        try {
            // 1. Any user with Expiration attribute in radcheck has already started/expired
            foreach (array_chunk($usernames, 500) as $uChunk) {
                $expUsers = Radcheck::query()
                    ->whereIn('username', $uChunk)
                    ->where('attribute', 'Expiration')
                    ->pluck('username')
                    ->all();

                foreach ($expUsers as $u) {
                    $used[strtolower((string) $u)] = true;
                }

                // 2. Any user with a radacct login session after voucher creation is used
                $acctRows = Radacct::query()
                    ->selectRaw('username, MAX(acctstarttime) as last_login')
                    ->whereIn('username', $uChunk)
                    ->whereNotNull('acctstarttime')
                    ->groupBy('username')
                    ->get();

                foreach ($acctRows as $row) {
                    $key = strtolower((string) $row->username);
                    $createdAt = $createdMap[$key] ?? null;
                    if (! $createdAt) {
                        $used[$key] = true;
                        continue;
                    }

                    try {
                        if (Carbon::parse($row->last_login)->greaterThanOrEqualTo($createdAt->copy()->subSeconds(5))) {
                            $used[$key] = true;
                        }
                    } catch (Throwable) {
                        $used[$key] = true;
                    }
                }
            }
        } catch (Throwable) {
            // If RADIUS DB is offline, fall back gracefully without crashing print
        }

        return $used;
    }

    public function destroy(Voucher $voucher): RedirectResponse
    {
        $username = $voucher->username;

        try {
            Radcheck::query()->where('username', $username)->delete();
            Radreply::query()->where('username', $username)->delete();
            Radusergroup::query()->where('username', $username)->delete();
        } catch (Throwable) {
            // Non-fatal
        }

        $voucher->delete();

        return redirect()
            ->back()
            ->with('success', "RADIUS user \"{$username}\" berhasil dihapus.");
    }

    public function destroyByUsername(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:120'],
        ]);
        $username = trim($validated['username']);

        try {
            Radcheck::query()->where('username', $username)->delete();
            Radreply::query()->where('username', $username)->delete();
            Radusergroup::query()->where('username', $username)->delete();
        } catch (Throwable) {
            // Non-fatal
        }

        Voucher::query()->where('username', $username)->delete();

        return redirect()
            ->back()
            ->with('success', "RADIUS user \"{$username}\" berhasil dihapus.");
    }

    public function destroyBatch(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'batch_code' => ['required', 'string', 'max:120'],
        ]);

        $vouchers = Voucher::query()
            ->where('batch_code', $validated['batch_code'])
            ->orWhere('comment', $validated['batch_code'])
            ->get();
        $usernames = $vouchers->pluck('username')->all();

        if (! empty($usernames)) {
            try {
                foreach (array_chunk($usernames, 500) as $uChunk) {
                    Radcheck::query()->whereIn('username', $uChunk)->delete();
                    Radreply::query()->whereIn('username', $uChunk)->delete();
                    Radusergroup::query()->whereIn('username', $uChunk)->delete();
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        foreach (array_chunk($vouchers->pluck('id')->all(), 500) as $idChunk) {
            Voucher::query()->whereIn('id', $idChunk)->delete();
        }

        return redirect()
            ->route('radius.users')
            ->with('success', sprintf('Batch "%s" (%d user) berhasil dihapus.', $validated['batch_code'], count($usernames)));
    }

    private function migrateRadiusUsernameIfChanged(string $oldUsername, string $newUsername): void
    {
        if ($oldUsername === '' || $oldUsername === $newUsername) {
            return;
        }

        // Preserve any Expiration attribute when renaming a username
        $expRow = Radcheck::query()
            ->where('username', $oldUsername)
            ->where('attribute', 'Expiration')
            ->first();

        if ($expRow && trim((string) $expRow->value) !== '') {
            Radcheck::updateOrCreate(
                ['username' => $newUsername, 'attribute' => 'Expiration'],
                ['op' => ':=', 'value' => $expRow->value]
            );
        }

        Radcheck::query()->where('username', $oldUsername)->delete();
        Radreply::query()->where('username', $oldUsername)->delete();
        Radusergroup::query()->where('username', $oldUsername)->delete();
    }

    /**
     * Bulk sync multiple vouchers/users to FreeRADIUS without N+1 queries.
     *
     * @param  iterable<int, Voucher|array<string, mixed>>  $vouchers
     */
    private function pushVouchersBatchToRadius(iterable $vouchers): void
    {
        $usernames = [];
        $radcheckRows = [];
        $radgroupRows = [];
        $radreplyRows = [];

        foreach ($vouchers as $voucher) {
            $username = is_array($voucher) ? (string) $voucher['username'] : (string) $voucher->username;
            $password = is_array($voucher) ? (string) $voucher['password'] : (string) $voucher->password;
            $profile = is_array($voucher) ? (string) ($voucher['profile'] ?? '') : (string) ($voucher->profile ?? '');
            $rateLimit = is_array($voucher) ? (string) ($voucher['rate_limit'] ?? '') : (string) ($voucher->rate_limit ?? '');

            $usernames[] = $username;

            $radcheckRows[] = [
                'username' => $username,
                'attribute' => 'Cleartext-Password',
                'op' => ':=',
                'value' => $password,
            ];

            if ($profile !== '' && $profile !== 'default') {
                $radgroupRows[] = [
                    'username' => $username,
                    'groupname' => $profile,
                    'priority' => 1,
                ];
            }

            if ($rateLimit !== '') {
                $radreplyRows[] = [
                    'username' => $username,
                    'attribute' => 'Mikrotik-Rate-Limit',
                    'op' => ':=',
                    'value' => $rateLimit,
                ];
            }
        }

        if (empty($usernames)) {
            return;
        }

        foreach (array_chunk($usernames, 500) as $uChunk) {
            Radcheck::query()
                ->where('attribute', 'Cleartext-Password')
                ->whereIn('username', $uChunk)
                ->delete();

            Radusergroup::query()
                ->whereIn('username', $uChunk)
                ->delete();

            Radreply::query()
                ->where('attribute', 'Mikrotik-Rate-Limit')
                ->whereIn('username', $uChunk)
                ->delete();
        }

        foreach (array_chunk($radcheckRows, 500) as $chunk) {
            Radcheck::insert($chunk);
        }

        foreach (array_chunk($radgroupRows, 500) as $chunk) {
            Radusergroup::insert($chunk);
        }

        foreach (array_chunk($radreplyRows, 500) as $chunk) {
            Radreply::insert($chunk);
        }
    }

    private function pushVoucherToRadius(Voucher $voucher): void
    {
        Radcheck::updateOrCreate(
            ['username' => $voucher->username, 'attribute' => 'Cleartext-Password'],
            ['op' => ':=', 'value' => $voucher->password]
        );

        Radusergroup::query()->where('username', $voucher->username)->delete();
        if ($voucher->profile && $voucher->profile !== 'default') {
            Radusergroup::create([
                'username' => $voucher->username,
                'groupname' => $voucher->profile,
                'priority' => 1,
            ]);
        }

        if ($voucher->rate_limit) {
            Radreply::updateOrCreate(
                ['username' => $voucher->username, 'attribute' => 'Mikrotik-Rate-Limit'],
                ['op' => ':=', 'value' => $voucher->rate_limit]
            );
        } else {
            Radreply::query()
                ->where('username', $voucher->username)
                ->where('attribute', 'Mikrotik-Rate-Limit')
                ->delete();
        }
    }

    private function randomCode(int $length, string $charset): string
    {
        $pool = match ($charset) {
            'num' => '234567890',
            'lower' => 'abcdefghjkmnpqrstuvwxyz',
            'upper' => 'ABCDEFGHJKLMNPQRSTUVWXYZ',
            default => '23456789ABCDEFGHJKLMNPQRSTUVWXYZ',
        };

        $max = strlen($pool) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $pool[random_int(0, $max)];
        }

        return $out;
    }
}
