<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\HotspotLogo;
use App\Models\VoucherTemplate;
use App\Services\TemplateSanitizer;
use App\Services\VoucherTemplatePresets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class TemplateController extends Controller
{
    public function index(Request $request): Response
    {
        // Ensure built-in templates exist in a single bulk query
        if (! VoucherTemplate::query()->exists()) {
            $now = now();
            $presets = array_map(static fn (array $preset): array => [
                ...$preset,
                'created_at' => $now,
                'updated_at' => $now,
            ], VoucherTemplatePresets::all());

            VoucherTemplate::insertOrIgnore($presets);
        }

        $templates = VoucherTemplate::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        $selectedSlug = $request->query('template');
        $activeTemplate = $selectedSlug
            ? ($templates->firstWhere('slug', $selectedSlug) ?? $templates->first())
            : ($templates->firstWhere('is_default', true) ?? $templates->first());

        $defaultLogo = HotspotLogo::query()
            ->orderByDesc('is_default')
            ->latest()
            ->first();

        return Inertia::render('Radius/TemplateEditor', [
            'templates' => $templates,
            'activeTemplateId' => $activeTemplate?->id,
            'branding' => AppSetting::branding(),
            'logoUrl' => $defaultLogo?->url,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'in:default,thermal,small,custom'],
            'html_content' => ['required', 'string'],
            'css_content' => ['nullable', 'string'],
            'is_default' => ['boolean'],
        ]);

        $baseSlug = Str::slug($validated['name']) ?: 'custom-template';
        $slug = $baseSlug;
        $counter = 1;
        while (VoucherTemplate::query()->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$counter++;
        }

        if (! empty($validated['is_default'])) {
            VoucherTemplate::query()->update(['is_default' => false]);
        }

        $template = VoucherTemplate::create([
            'name' => $validated['name'],
            'slug' => $slug,
            'type' => $validated['type'],
            'html_content' => TemplateSanitizer::sanitizeHtml($validated['html_content']),
            'css_content' => TemplateSanitizer::sanitizeCss($validated['css_content'] ?? ''),
            'is_default' => (bool) ($validated['is_default'] ?? false),
            'is_system' => false,
        ]);

        return redirect()
            ->route('radius.templates', ['template' => $template->slug])
            ->with('success', "Template \"{$template->name}\" berhasil dibuat.");
    }

    public function update(Request $request, VoucherTemplate $template): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'html_content' => ['required', 'string'],
            'css_content' => ['nullable', 'string'],
            'is_default' => ['boolean'],
        ]);

        if (! empty($validated['is_default'])) {
            VoucherTemplate::query()->where('id', '!=', $template->id)->update(['is_default' => false]);
        }

        $template->update([
            'name' => $validated['name'],
            'html_content' => TemplateSanitizer::sanitizeHtml($validated['html_content']),
            'css_content' => TemplateSanitizer::sanitizeCss($validated['css_content'] ?? ''),
            'is_default' => array_key_exists('is_default', $validated)
                ? (bool) $validated['is_default']
                : $template->is_default,
        ]);

        return redirect()
            ->route('radius.templates', ['template' => $template->slug])
            ->with('success', "Template \"{$template->name}\" berhasil disimpan.");
    }

    public function reset(VoucherTemplate $template): RedirectResponse
    {
        $preset = VoucherTemplatePresets::bySlug($template->slug);
        if (! $preset) {
            return redirect()
                ->route('radius.templates', ['template' => $template->slug])
                ->with('warning', 'Template kustom tidak memiliki preset bawaan untuk direset.');
        }

        $template->update([
            'html_content' => $preset['html_content'],
            'css_content' => $preset['css_content'],
        ]);

        return redirect()
            ->route('radius.templates', ['template' => $template->slug])
            ->with('success', "Template \"{$template->name}\" dikembalikan ke bawaan.");
    }

    public function destroy(VoucherTemplate $template): RedirectResponse
    {
        if ($template->is_system) {
            return redirect()
                ->route('radius.templates', ['template' => $template->slug])
                ->with('error', 'Template sistem bawaan tidak dapat dihapus (Anda bisa mereset atau mengeditnya).');
        }

        $name = $template->name;
        $wasDefault = $template->is_default;
        $template->delete();

        if ($wasDefault) {
            VoucherTemplate::query()->first()?->update(['is_default' => true]);
        }

        return redirect()
            ->route('radius.templates')
            ->with('success', "Template \"{$name}\" berhasil dihapus.");
    }
}
