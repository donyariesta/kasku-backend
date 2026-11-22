<?php

namespace App\Repositories;

use App\Models\Expense;
use App\Models\ExpenseDebt;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class ExpenseDebtRepository
{
    public function findLockedForTenant(string $tenantId, string $debtId): ?ExpenseDebt
    {
        return ExpenseDebt::query()
            ->where('tenantId', $tenantId)
            ->where('id', $debtId)
            ->lockForUpdate()
            ->first();
    }

    public function findItem(string $tenantId, string $debtId): ?ExpenseDebt
    {
        $debt = ExpenseDebt::query()
            ->with(['partner:id,name', 'member:id,name,houseNumber'])
            ->where('tenantId', $tenantId)
            ->where('id', $debtId)
            ->first();

        if (!$debt) {
            return null;
        }

        return $this->withPaymentStatus($debt, $this->paymentSummaries([$debt->id]));
    }

    public function listForTenant(string $tenantId, ?string $partnerId = null, bool $includePaid = false): Collection
    {
        $debts = ExpenseDebt::query()
            ->with(['partner:id,name', 'member:id,name,houseNumber'])
            ->where('tenantId', $tenantId)
            ->when($partnerId, fn ($q) => $q->where('partnerId', $partnerId))
            ->orderByDesc('date')
            ->orderByDesc('createdAt')
            ->get();

        $summaries = $this->paymentSummaries($debts->pluck('id')->all());

        return $debts
            ->map(fn (ExpenseDebt $debt) => $this->withPaymentStatus($debt, $summaries))
            ->filter(fn (ExpenseDebt $debt) => $includePaid || $debt->outstandingAmount > 0)
            ->values();
    }

    public function payableForTenant(string $tenantId): Collection
    {
        return $this->listForTenant($tenantId)
            ->sortBy(fn (ExpenseDebt $debt) => $debt->date->timestamp)
            ->values();
    }

    public function debtsDatedUntil(string $tenantId, $until): Collection
    {
        return ExpenseDebt::query()
            ->with('partner:id,name')
            ->where('tenantId', $tenantId)
            ->whereDate('date', '<=', $until)
            ->get();
    }

    public function debtsBetween(string $tenantId, $start, $end): Collection
    {
        return ExpenseDebt::query()
            ->with(['partner:id,name', 'member:id,name,houseNumber'])
            ->where('tenantId', $tenantId)
            ->whereBetween('date', [$start, $end])
            ->orderBy('date')
            ->orderBy('createdAt')
            ->get();
    }

    public function earliestPaymentDate(string $debtId): ?Carbon
    {
        $date = Expense::query()->where('expenseDebtId', $debtId)->min('date');

        return $date ? Carbon::parse($date) : null;
    }

    /**
     * Every linked expense counts as a payment regardless of its status.
     *
     * @param array<string> $debtIds
     * @return array<string, array{paid: float, payments: int}>
     */
    public function paymentSummaries(array $debtIds, $until = null): array
    {
        if ($debtIds === []) {
            return [];
        }

        return Expense::query()
            ->whereIn('expenseDebtId', $debtIds)
            ->when($until, fn ($q) => $q->whereDate('date', '<=', $until))
            ->select('expenseDebtId')
            ->selectRaw('SUM(amount) as paid')
            ->selectRaw('COUNT(*) as payments')
            ->groupBy('expenseDebtId')
            ->get()
            ->mapWithKeys(fn (Expense $row) => [
                $row->expenseDebtId => ['paid' => (float) $row->paid, 'payments' => (int) $row->payments],
            ])
            ->all();
    }

    /**
     * @param array<string, array{paid: float, payments: int}> $summaries
     */
    public function withPaymentStatus(ExpenseDebt $debt, array $summaries): ExpenseDebt
    {
        $summary = $summaries[$debt->id] ?? ['paid' => 0.0, 'payments' => 0];
        $paid = round($summary['paid'], 2);
        $outstanding = max(0.0, round((float) $debt->amount - $paid, 2));

        $status = match (true) {
            $paid <= 0 => 'unpaid',
            $outstanding > 0 => 'partial',
            default => 'paid',
        };

        return $debt
            ->setAttribute('paidAmount', $paid)
            ->setAttribute('outstandingAmount', $outstanding)
            ->setAttribute('paymentStatus', $status)
            ->setAttribute('hasPayments', $summary['payments'] > 0);
    }
}
