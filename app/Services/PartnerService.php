<?php

namespace App\Services;

use App\Models\Partner;
use App\Repositories\PartnerRepository;
use Illuminate\Validation\ValidationException;

class PartnerService
{
    public function __construct(private PartnerRepository $repository)
    {
    }

    public function create(string $tenantId, array $data): Partner
    {
        if ($this->repository->nameExists($tenantId, $data['name'])) {
            throw ValidationException::withMessages([
                'name' => 'Nama partner sudah digunakan.',
            ]);
        }

        return Partner::create([
            'tenantId' => $tenantId,
            'name' => $data['name'],
            'address' => $data['address'] ?? null,
            'status' => $data['status'] ?? Partner::STATUS_ACTIVE,
        ]);
    }

    public function update(string $tenantId, string $partnerId, array $data): Partner
    {
        $partner = $this->findOrFail($tenantId, $partnerId);

        if (isset($data['name']) && $this->repository->nameExists($tenantId, $data['name'], $partner->id)) {
            throw ValidationException::withMessages([
                'name' => 'Nama partner sudah digunakan.',
            ]);
        }

        $partner->fill(array_intersect_key($data, array_flip(['name', 'address', 'status'])))->save();

        return $partner;
    }

    public function delete(string $tenantId, string $partnerId): void
    {
        $partner = $this->findOrFail($tenantId, $partnerId);

        if ($this->repository->hasDebts($partner->id)) {
            throw ValidationException::withMessages([
                'partnerId' => 'Partner masih memiliki utang belanja. Nonaktifkan partner sebagai gantinya.',
            ]);
        }

        $partner->delete();
    }

    private function findOrFail(string $tenantId, string $partnerId): Partner
    {
        $partner = $this->repository->findForTenant($tenantId, $partnerId);

        if (!$partner) {
            throw ValidationException::withMessages([
                'partnerId' => 'Partner tidak ditemukan.',
            ]);
        }

        return $partner;
    }
}
