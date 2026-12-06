<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\HotspotLogo;
use App\Models\Router;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class LogoController extends Controller
{
    public function index(): Response
    {
        $logos = HotspotLogo::query()
            ->with('router:id,name')
            ->orderByDesc('is_default')
            ->orderByDesc('created_at')
            ->get();

        $routers = Router::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get(['id', 'name', 'host']);

        return Inertia::render('Radius/Logos', [
            'logos' => $logos,
            'routers' => $routers,
            'branding' => AppSetting::branding(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'logo' => ['required', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'name' => ['nullable', 'string', 'max:120'],
            'router_id' => ['nullable', 'integer', 'exists:routers,id'],
            'is_default' => ['boolean'],
        ], [
            'logo.required' => 'Pilih file logo terlebih dahulu.',
            'logo.image' => 'File yang diupload harus berupa gambar valid.',
            'logo.mimes' => 'Format logo harus PNG, JPG, JPEG, atau WEBP (SVG diblokir demi keamanan XSS).',
            'logo.max' => 'Ukuran maksimal logo adalah 2 MB.',
        ]);

        $file = $request->file('logo');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
        $baseName = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'logo';
        $filename = sprintf('logo-%s-%s.%s', $baseName, Str::lower(Str::random(6)), $ext);

        $path = $file->storeAs('logos', $filename, 'public');

        $shouldBeDefault = (bool) ($validated['is_default'] ?? false) || ! HotspotLogo::query()->exists();
        if ($shouldBeDefault) {
            HotspotLogo::query()->update(['is_default' => false]);
        }

        HotspotLogo::create([
            'router_id' => $validated['router_id'] ?? null,
            'name' => trim((string) ($validated['name'] ?? '')) ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'filename' => $filename,
            'path' => $path,
            'mime_type' => $file->getClientMimeType(),
            'size_bytes' => (int) $file->getSize(),
            'is_default' => $shouldBeDefault,
        ]);

        return redirect()
            ->route('radius.logos')
            ->with('success', "Logo \"{$filename}\" berhasil diupload.");
    }

    public function setDefault(HotspotLogo $logo): RedirectResponse
    {
        HotspotLogo::query()->update(['is_default' => false]);
        $logo->update(['is_default' => true]);

        return redirect()
            ->route('radius.logos')
            ->with('success', "Logo \"{$logo->name}\" dijadikan logo utama voucher.");
    }

    public function destroy(HotspotLogo $logo): RedirectResponse
    {
        $wasDefault = $logo->is_default;
        $name = $logo->name;

        if ($logo->path && Storage::disk('public')->exists($logo->path)) {
            Storage::disk('public')->delete($logo->path);
        }

        $logo->delete();

        if ($wasDefault) {
            $next = HotspotLogo::query()->latest()->first();
            $next?->update(['is_default' => true]);
        }

        return redirect()
            ->route('radius.logos')
            ->with('success', "Logo \"{$name}\" berhasil dihapus.");
    }

    public function updateBranding(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'hotspot_name' => ['required', 'string', 'max:100'],
            'dns_name' => ['required', 'string', 'max:150'],
            'currency' => ['required', 'string', 'max:16'],
            'wifi_ssid' => ['required', 'string', 'max:100'],
        ]);

        AppSetting::setMany(
            array_map(static fn ($value) => trim((string) $value), $validated)
        );

        return redirect()
            ->route('radius.logos')
            ->with('success', 'Pengaturan branding Hotspot berhasil disimpan.');
    }
}
