<?php

namespace App\Http\Controllers\Radius;

use App\Http\Controllers\Controller;
use App\Services\AppUpdateService;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class UpdateController extends Controller
{
    public function __construct(
        private readonly AppUpdateService $updateService,
    ) {}

    public function index(): Response
    {
        return Inertia::render('Radius/Updates', $this->updateService->currentState());
    }

    public function check(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'result' => $this->updateService->checkForUpdates(),
        ]);
    }

    public function apply(): JsonResponse
    {
        $res = $this->updateService->triggerUpdate();

        return response()->json($res, $res['started'] ? 200 : 422);
    }

    public function status(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'status' => $this->updateService->readUpdateStatus(),
        ]);
    }
}
