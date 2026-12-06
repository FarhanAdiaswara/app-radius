<?php

namespace App\Http\Controllers;

use App\Models\Router;
use App\Services\MikrotikProfileSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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
        $cleanup = $this->profileSync->cleanupSystemProfilesFromRouter($router);
        $router->delete();
        $this->profileSync->forgetCatalogCache();

        $note = $cleanup['deleted'] > 0
            ? " & {$cleanup['deleted']} profil sistem dihapus dari MikroTik"
            : '';

        if (! empty($cleanup['error'])) {
            return redirect()
                ->route('radius.sessions')
                ->with('warning', "Router \"{$name}\" berhasil dihapus, namun pembersihan profil di MikroTik gagal ({$cleanup['error']}).");
        }

        return redirect()
            ->route('radius.sessions')
            ->with('success', "Router \"{$name}\" berhasil dihapus{$note}.");
    }
}
