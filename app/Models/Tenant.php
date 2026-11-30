<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'Tenant';
    public const CREATED_AT = 'createdAt';
    public const UPDATED_AT = 'updatedAt';

    protected $fillable = ['name', 'slug'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'tenantId');
    }

    public function members(): HasMany
    {
        return $this->hasMany(Member::class, 'tenantId');
    }

    public function collectionTargets(): HasMany
    {
        return $this->hasMany(CollectionTarget::class, 'tenantId');
    }
}
