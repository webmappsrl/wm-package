<?php

namespace Wm\WmPackage\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Wm\WmPackage\Http\Controllers\Controller;
use Wm\WmPackage\Http\Requests\StoreReportRequest;
use Wm\WmPackage\Models\User;
use Wm\WmPackage\Services\Report\ReportService;

/**
 * Invio delle segnalazioni degli utenti (oc:9129).
 */
class ReportController extends Controller
{
    public function store(StoreReportRequest $request, ReportService $service): JsonResponse
    {
        $user = $request->user();

        $report = $service->store(
            $request->reportApp(),
            $request->reportForm(),
            $request->validated('data') ?? [],
            $request->file('files') ?? [],
            $user instanceof User ? $user : null,
        );

        return response()->json(['id' => $report->id], 201);
    }
}
