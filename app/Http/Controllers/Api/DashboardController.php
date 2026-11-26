<?php

namespace App\Http\Controllers\Api;

use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends BaseApiController
{
    public function __construct(private readonly DashboardService $dashboardService)
    {
    }

    public function financialOverview(Request $request): JsonResponse
    {
        return $this->respond($request, fn (string $tenantId) => $this->dashboardService->financialOverview($tenantId));
    }

    public function currentPeriodOverview(Request $request): JsonResponse
    {
        return $this->respond($request, fn (string $tenantId) => $this->dashboardService->currentPeriodOverview($tenantId));
    }

    public function historicalPerformance(Request $request): JsonResponse
    {
        return $this->respond($request, fn (string $tenantId) => $this->dashboardService->historicalPerformance($tenantId));
    }

    public function fundAccountDetails(Request $request): JsonResponse
    {
        return $this->respond($request, fn (string $tenantId) => $this->dashboardService->fundAccountDetails($tenantId));
    }

    private function respond(Request $request, callable $callback): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['error' => 'Tenant ID is required'], 400);
        }

        return response()->json($callback($tenantId));
    }
}
