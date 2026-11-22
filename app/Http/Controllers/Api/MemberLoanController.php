<?php

namespace App\Http\Controllers\Api;

use App\Repositories\MemberLoanRepository;
use App\Services\MemberLoanService;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemberLoanController extends BaseApiController
{
    public function __construct(
        private MemberLoanRepository $repository,
        private MemberLoanService $service,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $memberId = $request->query('memberId');

        return response()->json($this->repository->listForTenant($tenantId, $memberId));
    }

    public function outstanding(Request $request, string $memberId): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        return response()->json($this->repository->outstandingLoansForMember($tenantId, $memberId));
    }

    public function store(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $data = $request->validate([
            'debtorMemberId' => 'required|uuid',
            'approverMemberId' => 'required|uuid',
            'fundsAccountId' => 'required|uuid',
            'amount' => 'required|numeric|gt:0',
            'loanDate' => 'required|date',
            'isPublic' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:1000',
        ]);

        $loan = $this->service->issue($this->resolveTenantId($request), $data, $request->user());

        return response()->json($loan->load(['debtor:id,name', 'approver:id,name', 'fundsAccount:id,name']), 201);
    }

    public function update(Request $request, string $loanId): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $data = $request->validate([
            'isPublic' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:1000',
        ]);

        return response()->json($this->service->update($this->resolveTenantId($request), $loanId, $data));
    }

    public function repay(Request $request, string $loanId): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'date' => 'nullable|date',
            'payorAlias' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ]);

        $payment = $this->service->repay($this->resolveTenantId($request), $loanId, $data, $request->user());

        return response()->json($payment->load(['member', 'breakdowns.fundsAccount']), 201);
    }

    public function destroy(Request $request, string $loanId): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $this->service->delete($this->resolveTenantId($request), $loanId);

        return response()->json(['message' => 'Loan deleted']);
    }
}
