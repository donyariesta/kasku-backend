<?php

namespace App\Repositories;

use App\Models\ExpenseDebt;
use App\Models\Partner;
use Illuminate\Database\Eloquent\Collection;

class PartnerRepository
{
    public function listForTenant(string $tenantId): Collection
    {
        return Partner::query()
            ->where('tenantId', $tenantId)
            ->orderBy('name')
            ->get();
    }

    public function nameExists(string $tenantId, string $name, ?string $exceptId = null): bool
    {
        return Partner::query()
            ->where('tenantId', $tenantId)
            ->where('name', $name)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }

    public function findForTenant(string $tenantId, string $partnerId): ?Partner
    {
        return Partner::query()
            ->where('tenantId', $tenantId)
            ->where('id', $partnerId)
            ->first();
    }

    public function hasDebts(string $partnerId): bool
    {
        return ExpenseDebt::query()->where('partnerId', $partnerId)->exists();
    }
}
