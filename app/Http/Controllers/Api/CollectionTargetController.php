<?php

namespace App\Http\Controllers\Api;

use App\Models\CollectionTarget;
use App\Repositories\CollectionTargetRepository;
use App\Services\CollectionTargetService;
use App\Support\Constants;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CollectionTargetController extends BaseApiController
{
    public function __construct(
        private readonly CollectionTargetService $service,
        private readonly CollectionTargetRepository $repository,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if ($error = $this->guard($request, $tenantId)) {
            return $error;
        }

        return response()->json($this->service->list($tenantId));
    }

    public function store(Request $request): JsonResponse
    {
        if ($error = $this->guard($request, $tenantId)) {
            return $error;
        }

        $record = $this->service->create($tenantId, $this->validated($request));

        return response()->json($this->present($record), 201);
    }

    public function update(Request $request, string $collectionTarget): JsonResponse
    {
        if ($error = $this->guard($request, $tenantId)) {
            return $error;
        }

        $record = $this->findOrFail($request, $collectionTarget);
        $record = $this->service->update($record, $this->validated($request));

        return response()->json($this->present($record));
    }

    public function destroy(Request $request, string $collectionTarget): JsonResponse
    {
        if ($error = $this->guard($request, $tenantId)) {
            return $error;
        }

        $this->service->delete($this->findOrFail($request, $collectionTarget));

        return response()->json(['success' => true]);
    }

    public function updateFinancialPeriod(Request $request): JsonResponse
    {
        if ($error = $this->guard($request, $tenantId)) {
            return $error;
        }

        $data = $request->validate([
            'financialPeriod' => ['required', Rule::in(Constants::FINANCIAL_PERIODS)],
        ]);

        return response()->json([
            'financialPeriod' => $this->service->changeFinancialPeriod($tenantId, $data['financialPeriod']),
        ]);
    }

    private function guard(Request $request, ?string &$tenantId): ?JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['error' => 'tenantId is required'], 400);
        }

        return null;
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'target' => 'required|numeric|between:0,100|decimal:0,2',
            'roundingPreference' => ['required', Rule::in(CollectionTarget::ROUNDING_PREFERENCES)],
            'effectiveDate' => 'nullable|date',
        ]);
    }

    private function findOrFail(Request $request, string $id): CollectionTarget
    {
        $user = $request->user();
        $tenantId = $user->role === Roles::SUPER_ADMIN ? null : $user->tenantId;
        $record = $this->repository->find($id, $tenantId);
        abort_unless($record, 404);

        return $record;
    }

    private function present(CollectionTarget $record): array
    {
        return [
            'id' => $record->id,
            'effectiveDate' => $record->isBaseline() ? null : $record->effectiveDate->toDateString(),
            'target' => $record->target,
            'roundingPreference' => $record->roundingPreference,
        ];
    }
}
