<?php

namespace App\Repositories;

use App\Models\CollectionTarget;
use Illuminate\Support\Collection;

class CollectionTargetRepository
{
    /** @return Collection<int, CollectionTarget> ordered by effectiveDate ascending */
    public function forTenant(string $tenantId): Collection
    {
        return CollectionTarget::query()
            ->where('tenantId', $tenantId)
            ->orderBy('effectiveDate')
            ->get();
    }

    public function find(string $id, ?string $tenantId = null): ?CollectionTarget
    {
        return CollectionTarget::query()
            ->where('id', $id)
            ->when($tenantId, fn ($q) => $q->where('tenantId', $tenantId))
            ->first();
    }

    public function count(string $tenantId): int
    {
        return CollectionTarget::query()->where('tenantId', $tenantId)->count();
    }

    public function existsOnDate(string $tenantId, string $date, ?string $ignoreId = null): bool
    {
        return CollectionTarget::query()
            ->where('tenantId', $tenantId)
            ->whereDate('effectiveDate', $date)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }

    public function create(array $attributes): CollectionTarget
    {
        return CollectionTarget::create($attributes);
    }

    public function update(CollectionTarget $record, array $attributes): CollectionTarget
    {
        $record->fill($attributes)->save();

        return $record;
    }

    public function delete(CollectionTarget $record): void
    {
        $record->delete();
    }
}
