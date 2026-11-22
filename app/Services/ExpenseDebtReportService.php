<?php

namespace App\Services;

use App\Models\ExpenseDebt;
use App\Repositories\ExpenseDebtRepository;
use Illuminate\Support\Collection;

class ExpenseDebtReportService
{
    public function __construct(private ExpenseDebtRepository $repository)
    {
    }

    /**
     * Outstanding shopping debt per partner as of the given date. Null when nothing is outstanding.
     */
    public function summaryUntil(string $tenantId, $asOf): ?array
    {
        $debts = $this->repository->debtsDatedUntil($tenantId, $asOf);
        $summaries = $this->repository->paymentSummaries($debts->pluck('id')->all(), $asOf);

        $rows = $debts
            ->map(fn (ExpenseDebt $debt) => $this->repository->withPaymentStatus($debt, $summaries))
            ->filter(fn (ExpenseDebt $debt) => $debt->outstandingAmount > 0)
            ->groupBy('partnerId')
            ->map(fn (Collection $group) => [
                'partnerId' => $group->first()->partnerId,
                'partnerName' => $group->first()->partner->name,
                'outstandingAmount' => round($group->sum('outstandingAmount'), 2),
            ])
            ->sortBy('partnerName', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $total = round($rows->sum('outstandingAmount'), 2);

        if ($total <= 0) {
            return null;
        }

        return [
            'asOfDate' => $asOf->toDateString(),
            'rows' => $rows->all(),
            'total' => $total,
        ];
    }

    /**
     * Debts recorded within the period, without partner contact details.
     */
    public function transactionsBetween(string $tenantId, $start, $end): array
    {
        return $this->repository
            ->debtsBetween($tenantId, $start, $end)
            ->map(fn (ExpenseDebt $debt) => [
                'id' => $debt->id,
                'date' => $debt->date->toDateString(),
                'title' => $debt->name,
                'partnerName' => $debt->partner->name,
                'memberName' => $debt->member->name,
                'houseNumber' => $debt->member->houseNumber,
                'amount' => (float) $debt->amount,
                'description' => $debt->details,
            ])
            ->values()
            ->all();
    }
}
