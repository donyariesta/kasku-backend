<?php

namespace App\Http\Controllers\Api;

use App\Repositories\ExpenseDebtRepository;
use App\Services\ExpenseDebtService;
use App\Support\Roles;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseDebtController extends BaseApiController
{
    public function __construct(
        private ExpenseDebtRepository $repository,
        private ExpenseDebtService $service,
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

        $data = $request->validate([
            'partnerId' => 'nullable|uuid',
            'includePaid' => 'nullable|boolean',
        ]);

        return response()->json(
            $this->repository->listForTenant(
                $tenantId,
                $data['partnerId'] ?? null,
                filter_var($data['includePaid'] ?? false, FILTER_VALIDATE_BOOLEAN),
            )
        );
    }

    public function payable(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['error' => 'Tenant ID is required'], 400);
        }

        return response()->json($this->repository->payableForTenant($tenantId));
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
            'partnerId' => 'required|uuid',
            'memberId' => 'required|uuid',
            'name' => 'required|string|max:255',
            'amount' => 'required|numeric|gt:0',
            'date' => 'required|date',
            'details' => 'nullable|string|max:1000',
        ]);

        $debt = $this->service->create($tenantId, $data, $request->user());

        return response()->json($debt, 201);
    }

    public function update(Request $request, string $debtId): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['error' => 'Tenant ID is required'], 400);
        }

        $data = $request->validate([
            'partnerId' => 'sometimes|uuid',
            'memberId' => 'sometimes|uuid',
            'name' => 'sometimes|string|max:255',
            'amount' => 'sometimes|numeric|gt:0',
            'date' => 'sometimes|date',
            'details' => 'nullable|string|max:1000',
        ]);

        $debt = $this->service->update($tenantId, $debtId, $data);

        return response()->json($debt);
    }

    public function destroy(Request $request, string $debtId): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['error' => 'Tenant ID is required'], 400);
        }

        try {
            $this->service->delete($tenantId, $debtId);
        } catch (QueryException $e) {
            return response()->json(['error' => 'Cannot delete expense debt: referenced by other records.'], 400);
        }

        return response()->json(['message' => 'Expense debt deleted']);
    }
}
