<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Radius\Nas;
use App\Models\Router;
use App\Services\MikrotikProfileSyncService;
use App\Services\MikrotikService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

class RouterController extends Controller
{
    public function __construct(
        private readonly MikrotikProfileSyncService $profileSync,
    ) {}
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'host' => ['required', 'string', 'max:255'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'username' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:255'],
            'timeout' => ['required', 'integer', 'min:1', 'max:30'],
            'use_ssl' => ['boolean'],
            'radius_secret' => ['nullable', 'string', 'max:255'],
            'coa_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'service_type' => ['required', 'in:hotspot,pppoe,both'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
        ]);

        $validated['use_ssl'] = (bool) ($validated['use_ssl'] ?? ((int) $validated['port'] === 8729));
        $validated['coa_port'] = (int) ($validated['coa_port'] ?? 3799);
        $validated['is_active'] = (bool) ($validated['is_active'] ?? true);

        $router = Router::create($validated);
        $this->profileSync->forgetCatalogCache();
        $syncRes = $this->profileSync->syncSystemProfilesToRouter($router);

        $note = $syncRes['created'] > 0
            ? " & {$syncRes['created']} profil sistem otomatis ditambahkan ke MikroTik"
            : '';

        if (! empty($syncRes['error'])) {
            return redirect()
                ->route('radius.sessions', ['router_id' => $router->id])
                ->with('warning', "Router \"{$router->name}\" berhasil ditambahkan, namun auto-sync profil gagal ({$syncRes['error']}).");
        }

        return redirect()
            ->route('radius.sessions', ['router_id' => $router->id])
            ->with('success', "Router \"{$router->name}\" berhasil ditambahkan{$note}.");
    }

    public function update(Request $request, Router $router): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'host' => ['required', 'string', 'max:255'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'username' => ['required', 'string', 'max:120'],
            'password' => ['nullable', 'string', 'max:255'],
            'timeout' => ['required', 'integer', 'min:1', 'max:30'],
            'use_ssl' => ['boolean'],
            'radius_secret' => ['nullable', 'string', 'max:255'],
            'coa_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'service_type' => ['required', 'in:hotspot,pppoe,both'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
        ]);

        if (empty($validated['password'])) {
            unset($validated['password']);
        }

        if (! array_key_exists('radius_secret', $validated) || $validated['radius_secret'] === '') {
            unset($validated['radius_secret']);
        }

        $validated['use_ssl'] = (bool) ($validated['use_ssl'] ?? ((int) $validated['port'] === 8729));
        $validated['coa_port'] = (int) ($validated['coa_port'] ?? $router->coa_port ?? 3799);
        $validated['is_active'] = (bool) ($validated['is_active'] ?? true);

        $router->update($validated);
        $this->profileSync->forgetCatalogCache();
        $syncRes = $this->profileSync->syncSystemProfilesToRouter($router->fresh());

        $note = $syncRes['created'] > 0
            ? " & {$syncRes['created']} profil sistem otomatis ditambahkan ke MikroTik"
            : '';

        if (! empty($syncRes['error'])) {
            return redirect()
                ->route('radius.sessions', ['router_id' => $router->id])
                ->with('warning', "Konfigurasi router \"{$router->name}\" diperbarui, namun auto-sync profil gagal ({$syncRes['error']}).");
        }

        return redirect()
            ->route('radius.sessions', ['router_id' => $router->id])
            ->with('success', "Konfigurasi router \"{$router->name}\" berhasil diperbarui{$note}.");
    }

    public function destroy(Router $router): RedirectResponse
    {
        $name = $router->name;
        $host = $router->host;
        $appHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $candidateRadiusIps = array_values(array_unique(array_filter([
            trim((string) ($router->radius_server_ip ?? '')),
            trim((string) AppSetting::getValue('radius_server_ip', '')),
            filter_var($appHost, FILTER_VALIDATE_IP) ? $appHost : '',
        ])));

        $notes = [];
        $warnings = [];

        $cleanup = $this->profileSync->cleanupSystemProfilesFromRouter($router);
        if ($cleanup['deleted'] > 0) {
            $notes[] = "{$cleanup['deleted']} profil sistem dihapus dari MikroTik";
        }
        if (! empty($cleanup['error'])) {
            $warnings[] = 'pembersihan profil di MikroTik gagal ('.$cleanup['error'].')';
        }

        try {
            $resetRes = MikrotikService::fromRouter($router, maxTimeout: 8)->removeRadiusConfig(
                radiusServerIps: $candidateRadiusIps,
                radiusSecret: $router->radius_secret,
            );
            $notes[] = sprintf(
                'RADIUS MikroTik dikembalikan ke awal (%d client dihapus, Hotspot %d profil & PPP AAA use-radius=no)',
                $resetRes['removed_radius'],
                $resetRes['hotspot_profiles_reset']
            );
            if (! empty($resetRes['errors'])) {
                $warnings[] = 'sebagian reset RADIUS MikroTik bermasalah ('.implode('; ', $resetRes['errors']).')';
            }
        } catch (Throwable $e) {
            $warnings[] = 'reset konfigurasi RADIUS di MikroTik gagal ('.$e->getMessage().')';
        }

        try {
            Nas::query()->where('nasname', $host)->delete();
        } catch (Throwable) {
            // Non-fatal if RADIUS DB is offline
        }

        $router->delete();
        $this->profileSync->forgetCatalogCache();

        $suffix = ! empty($notes) ? ' & '.implode(' + ', $notes) : '';

        if (! empty($warnings)) {
            return redirect()
                ->route('radius.sessions')
                ->with('warning', "Router \"{$name}\" berhasil dihapus{$suffix}, namun: ".implode('; ', $warnings).'.');
        }

        return redirect()
            ->route('radius.sessions')
            ->with('success', "Router \"{$name}\" berhasil dihapus{$suffix}.");
    }
}
