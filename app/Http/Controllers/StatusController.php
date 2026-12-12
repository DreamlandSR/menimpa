<?php

namespace App\Http\Controllers;

use App\Services\Status\SystemStatus;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class StatusController extends Controller
{
    public function show(SystemStatus $status): Response
    {
        return Inertia::render('Status', [
            'report' => $status->report(),
            'strings' => [...(array) __('status'), 'run_types' => __('runs.type')],
        ]);
    }

    /** GET /api/v1/status: dipakai tombol "Periksa lagi" di halaman status. */
    public function api(SystemStatus $status): JsonResponse
    {
        return response()->json($status->report());
    }
}
