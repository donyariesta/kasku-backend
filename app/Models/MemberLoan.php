<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MemberLoan extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'MemberLoan';

    const CREATED_AT = 'createdAt';
    const UPDATED_AT = 'updatedAt';

    public static $snakeAttributes = false;

    protected $fillable = [
        'tenantId',
        'debtorMemberId',
        'approverMemberId',
        'fundsAccountId',
        'amount',
        'loanDate',
        'isPublic',
        'createdBy',
        'notes',
    ];

    protected $casts = [
        'amount' => 'float',
        'loanDate' => 'date',
        'isPublic' => 'boolean',
    ];

    public function debtor(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'debtorMemberId');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'approverMemberId');
    }

    public function fundsAccount(): BelongsTo
    {
        return $this->belongsTo(FundsAccount::class, 'fundsAccountId');
    }

    public function repayments(): HasMany
    {
        return $this->hasMany(Payment::class, 'loanId');
    }
}
