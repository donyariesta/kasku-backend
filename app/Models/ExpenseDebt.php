<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseDebt extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'ExpenseDebt';
    const CREATED_AT = 'createdAt';
    const UPDATED_AT = 'updatedAt';
    public static $snakeAttributes = false;

    protected $fillable = [
        'tenantId',
        'partnerId',
        'memberId',
        'name',
        'amount',
        'date',
        'details',
        'createdBy',
    ];

    protected $casts = [
        'date' => 'date',
        'amount' => 'float',
    ];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'partnerId');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'memberId');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'expenseDebtId');
    }
}
