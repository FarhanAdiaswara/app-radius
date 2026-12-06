<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\HotspotLogo;
use App\Models\Voucher;
use Inertia\Inertia;
use Inertia\Response;

class QrController extends Controller
{
    public function index(): Response
    {
        $recentVouchers = Voucher::query()
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'username', 'password', 'profile', 'validity', 'price', 'batch_code']);

        $defaultLogo = HotspotLogo::query()
            ->orderByDesc('is_default')
            ->latest()
            ->first();

        return Inertia::render('Radius/QrCode', [
            'branding' => AppSetting::branding(),
            'logoUrl' => $defaultLogo?->url,
            'recentVouchers' => $recentVouchers,
        ]);
    }
}
