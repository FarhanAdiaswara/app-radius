<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\Router;
use App\Services\RadiusStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class StatusController extends Controller
{
    public function __construct(
        private readonly RadiusStatusService $statusService,
    ) {}

    /**
     * Admin Status Checker page + embed snippet builder for MikroTik login page.
     */
    public function index(Request $request): Response
    {
        $routers = Router::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get(['id', 'name', 'host', 'port']);

        $username = trim((string) $request->query('name', ''));
        $source = (string) $request->query('source', 'auto');
        $routerId = $request->integer('router_id') ?: null;

        $result = $username !== ''
            ? $this->statusService->lookup($username, $routerId, $source)
            : null;

        return Inertia::render('Radius/Status', [
            'routers' => $routers,
            'branding' => AppSetting::branding(),
            'baseUrl' => url('/'),
            'initialQuery' => [
                'name' => $username,
                'source' => $source,
                'router_id' => $routerId,
            ],
            'initialResult' => $result,
        ]);
    }

    /**
     * Public Mikhmon-compatible status endpoint (/status?name=USER&format=html|json).
     * Can be embedded directly in MikroTik Hotspot status.html <iframe> or called via fetch().
     */
    public function publicStatus(Request $request): HttpResponse|JsonResponse
    {
        $username = mb_substr(trim((string) $request->query('name', '')), 0, 128);
        $rawSource = strtolower(trim((string) $request->query('source', 'auto')));
        $source = $rawSource === 'radius' ? 'radius' : 'auto';
        $format = strtolower(trim((string) $request->query('format', 'html')));
        $rawTheme = strtolower(trim((string) $request->query('theme', 'light')));
        $theme = in_array($rawTheme, ['light', 'dark', 'transparent'], true) ? $rawTheme : 'light';

        // Public unauthenticated requests query FreeRADIUS + local vouchers only (no unauthenticated MikroTik API fan-out)
        $data = $this->statusService->lookup($username, null, $source, allowMikrotikFallback: false);

        if ($format === 'json' || $request->expectsJson()) {
            return response()
                ->json($data)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        $branding = AppSetting::branding();

        return response()
            ->view('status.embed', [
                'hotspotName' => $branding['hotspot_name'],
                'username' => $username,
                'expired' => $data['expired'] ?: '-',
                'theme' => $theme,
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate')
            ->header('Access-Control-Allow-Origin', '*');
    }
}
