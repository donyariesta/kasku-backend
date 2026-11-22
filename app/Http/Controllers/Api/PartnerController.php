<?php

namespace App\Http\Controllers\Api;

use App\Repositories\PartnerRepository;
use App\Services\PartnerService;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerController extends BaseApiController
{
    public function __construct(
        private PartnerRepository $repository,
        private PartnerService $service,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['error' => 'Tenant ID is required'], 400);
        }

        return response()->json($this->repository->listForTenant($tenantId));
    }

    public function store(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['error' => 'Tenant ID is required'], 400);
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'address' => 'nullable|string|max:1000',
            'status' => 'nullable|in:active,inactive',
        ]);

        $partner = $this->service->create($tenantId, $data);

        return response()->json($partner, 201);
    }

    public function update(Request $request, string $partnerId): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['error' => 'Tenant ID is required'], 400);
        }

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'address' => 'nullable|string|max:1000',
            'status' => 'sometimes|required|in:active,inactive',
        ]);

        return response()->json($this->service->update($tenantId, $partnerId, $data));
    }

    public function destroy(Request $request, string $partnerId): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['error' => 'Tenant ID is required'], 400);
        }

        $this->service->delete($tenantId, $partnerId);

        return response()->json(['message' => 'Partner deleted']);
    }
}
