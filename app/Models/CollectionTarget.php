<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollectionTarget extends Model
{
    use HasFactory, HasUuids;

    public const CREATED_AT = 'createdAt';
    public const UPDATED_AT = 'updatedAt';

    /** Stored as effectiveDate for tenants without a financial period (applies to every date). */
    public const BASELINE_DATE = '1970-01-01';

    public const ROUNDING_UP = 'up';
    public const ROUNDING_FLOOR = 'floor';
    public const ROUNDING_PREFERENCES = [self::ROUNDING_UP, self::ROUNDING_FLOOR];

    /** Applied when a tenant has no applicable configuration. */
    public const MISSING_TARGET = 0.0;
    public const MISSING_ROUNDING = self::ROUNDING_FLOOR;

    protected $table = 'CollectionTarget';

    protected $fillable = ['tenantId', 'effectiveDate', 'target', 'roundingPreference'];

    protected $casts = [
        'effectiveDate' => 'date',
        'target' => 'float',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenantId');
    }

    public function isBaseline(): bool
    {
        return $this->effectiveDate->toDateString() === self::BASELINE_DATE;
    }
}
