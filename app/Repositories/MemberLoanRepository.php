<?php

namespace App\Repositories;

use App\Models\MemberLoan;
use App\Models\Payment;
use App\Support\PaymentCode;
use Illuminate\Support\Facades\DB;

class MemberLoanRepository
{
    public function paidRepaymentsQuery(string $loanId)
    {
        return Payment::query()
            ->where('loanId', $loanId)
            ->where('status', 'paid')
            ->where('code', PaymentCode::DEBT_REPAYMENT);
    }

    public function repaidAmount(string $loanId, $until = null): float
    {
        return (float) $this->paidRepaymentsQuery($loanId)
            ->when($until, fn ($q) => $q->where('date', '<=', $until))
            ->sum('amount');
    }

    public function findLockedForTenant(string $tenantId, string $loanId): ?MemberLoan
    {
        return MemberLoan::query()
            ->where('tenantId', $tenantId)
            ->where('id', $loanId)
            ->lockForUpdate()
            ->first();
    }

    public function listForTenant(string $tenantId, ?string $memberId = null)
    {
        $loans = MemberLoan::query()
            ->with(['debtor:id,name,houseNumber', 'approver:id,name', 'fundsAccount:id,name'])
            ->where('tenantId', $tenantId)
            ->when($memberId, fn ($q) => $q->where('debtorMemberId', $memberId))
            ->orderByDesc('loanDate')
            ->orderByDesc('createdAt')
            ->get();

        $repaid = $this->repaidByLoan($loans->pluck('id')->all());

        return $loans->each(fn (MemberLoan $loan) => $loan->setAttribute(
            'outstandingAmount',
            max(0, round((float) $loan->amount - ($repaid[$loan->id] ?? 0), 2))
        )->setAttribute('hasRepayments', isset($repaid[$loan->id])));
    }

    public function outstandingLoansForMember(string $tenantId, string $memberId)
    {
        return MemberLoan::query()
            ->with('fundsAccount:id,name,active')
            ->where('tenantId', $tenantId)
            ->where('debtorMemberId', $memberId)
            ->orderBy('loanDate')
            ->get()
            ->map(function (MemberLoan $loan) {
                $loan->setAttribute('outstandingAmount', max(0, round((float) $loan->amount - $this->repaidAmount($loan->id), 2)));
                return $loan;
            })
            ->filter(fn (MemberLoan $loan) => (float) $loan->getAttribute('outstandingAmount') > 0)
            ->values();
    }

    /**
     * Sum of outstanding principal for the given loans through the given date.
     * Loans with loanDate after $until are not included.
     */
    public function outstandingPrincipalUntil(string $tenantId, $until, bool $publicOnly): float
    {
        $loans = MemberLoan::query()
            ->where('tenantId', $tenantId)
            ->whereDate('loanDate', '<=', $until)
            ->when($publicOnly, fn ($q) => $q->where('isPublic', true))
            ->get(['id', 'amount']);

        if ($loans->isEmpty()) {
            return 0.0;
        }

        $repaid = $this->repaidByLoan($loans->pluck('id')->all(), $until);

        return round($loans->sum(fn (MemberLoan $loan) => max(0, (float) $loan->amount - ($repaid[$loan->id] ?? 0))), 2);
    }

    /**
     * Disbursed principal per funds account for loans issued on or before $until.
     */
    public function disbursedUntil(string $tenantId, $until, ?string $fundsAccountId, bool $publicOnly)
    {
        return MemberLoan::query()
            ->where('tenantId', $tenantId)
            ->whereDate('loanDate', '<=', $until)
            ->when($fundsAccountId, fn ($q) => $q->where('fundsAccountId', $fundsAccountId))
            ->when($publicOnly, fn ($q) => $q->where('isPublic', true))
            ->select('fundsAccountId')
            ->selectRaw('SUM(amount) as amount')
            ->groupBy('fundsAccountId')
            ->get()
            ->pluck('amount', 'fundsAccountId');
    }

    /**
     * Public loans issued within the period.
     */
    public function publicDisbursementsBetween(string $tenantId, $start, $end)
    {
        return MemberLoan::query()
            ->where('tenantId', $tenantId)
            ->where('isPublic', true)
            ->whereBetween('loanDate', [$start, $end])
            ->with('debtor:id,name,houseNumber')
            ->get();
    }

    /**
     * Repayments of public loans dated within the period.
     */
    public function publicRepaymentsBetween(string $tenantId, $start, $end)
    {
        return Payment::query()
            ->where('tenantId', $tenantId)
            ->where('code', PaymentCode::DEBT_REPAYMENT)
            ->where('status', 'paid')
            ->whereBetween('date', [$start, $end])
            ->whereHas('loan', fn ($q) => $q->where('isPublic', true))
            ->with(['loan.debtor:id,name,houseNumber', 'loan.fundsAccount:id,name'])
            ->get();
    }

    /**
     * @param array<string> $loanIds
     * @return array<string, float>
     */
    public function repaidByLoan(array $loanIds, $until = null): array
    {
        return Payment::query()
            ->whereIn('loanId', $loanIds)
            ->where('status', 'paid')
            ->where('code', PaymentCode::DEBT_REPAYMENT)
            ->when($until, fn ($q) => $q->whereDate('date', '<=', $until))
            ->select('loanId', DB::raw('SUM(amount) as total'))
            ->groupBy('loanId')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->loanId => (float) $row->total])
            ->all();
    }
}
