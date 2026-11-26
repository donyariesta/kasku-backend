<?php

namespace App\Services;

use App\Models\ExpenseDebt;
use App\Models\ExpenseSourceOfFunds;
use App\Models\FundsAccount;
use App\Models\FundsTransfer;
use App\Models\MemberLoan;
use App\Models\Payment;
use App\Models\PaymentAux;
use App\Models\PaymentBreakdown;
use App\Support\PaymentCode;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Set-based fund account balances: Balance = (A + D) - (B + C + E).
 * A payments, B paid expenses, C transfers out, D transfers in, E outstanding member loans.
 */
class FundsAccountBalanceCalculator
{
    public const PENDING_EXPENSE_STATUSES = ['pending', 'unpaid'];

    /**
     * @return Collection<string, array<string, mixed>> keyed by funds account id
     */
    public function balances(string $tenantId, ?Carbon $startDate = null, ?Carbon $asOf = null): Collection
    {
        $asOf = ($asOf ?? Carbon::now())->copy()->endOfDay();
        $accounts = FundsAccount::query()->where('tenantId', $tenantId)->orderBy('name')->get();
        $depositId = $accounts->first(fn (FundsAccount $a) => $a->isDeposit())?->id;

        $payments = $this->paymentTotals($tenantId, $startDate, $asOf, $depositId);
        $expenses = $this->expenseTotals($tenantId, $startDate, $asOf);
        $transfersOut = $this->transferTotals($tenantId, 'fromFundsAccountId', $startDate, $asOf);
        $transfersIn = $this->transferTotals($tenantId, 'toFundsAccountId', $startDate, $asOf);
        $loans = $this->outstandingLoanTotals($tenantId, $startDate, $asOf);

        return $accounts->mapWithKeys(function (FundsAccount $account) use ($payments, $expenses, $transfersOut, $transfersIn, $loans) {
            $a = (float) ($payments[$account->id] ?? 0);
            $b = (float) ($expenses[$account->id] ?? 0);
            $c = (float) ($transfersOut[$account->id] ?? 0);
            $d = (float) ($transfersIn[$account->id] ?? 0);
            $e = (float) ($loans[$account->id] ?? 0);

            return [$account->id => [
                'id' => $account->id,
                'name' => $account->name,
                'groupId' => $account->groupId,
                'active' => (bool) $account->active,
                'isDeposit' => $account->isDeposit(),
                'isPublic' => empty($account->groupId) && !$account->isDeposit(),
                'isPrivate' => !empty($account->groupId),
                'payments' => $a,
                'expenses' => $b,
                'transfersOut' => $c,
                'transfersIn' => $d,
                'outstandingLoans' => $e,
                'balance' => round(($a + $d) - ($b + $c + $e), 2),
            ]];
        });
    }

    public function sumBalances(Collection $balances, callable $filter): float
    {
        return round((float) $balances->filter($filter)->sum('balance'), 2);
    }

    /**
     * Outstanding principal (amount minus paid repayments) of every loan, per funds account.
     * Not filtered by isPublic.
     *
     * @return array<string, float>
     */
    public function outstandingLoanTotals(string $tenantId, ?Carbon $startDate, ?Carbon $asOf = null): array
    {
        $loans = MemberLoan::query()
            ->where('tenantId', $tenantId)
            ->when($startDate, fn ($q) => $q->whereDate('loanDate', '>=', $startDate->toDateString()))
            ->when($asOf, fn ($q) => $q->whereDate('loanDate', '<=', $asOf->toDateString()))
            ->get(['id', 'fundsAccountId', 'amount']);

        if ($loans->isEmpty()) {
            return [];
        }

        $repaid = Payment::query()
            ->where('tenantId', $tenantId)
            ->whereNotNull('loanId')
            ->where('status', 'paid')
            ->where('code', PaymentCode::DEBT_REPAYMENT)
            ->select('loanId', DB::raw('SUM(amount) as total'))
            ->groupBy('loanId')
            ->pluck('total', 'loanId');

        $totals = [];
        foreach ($loans as $loan) {
            $outstanding = max(0.0, (float) $loan->amount - (float) ($repaid[$loan->id] ?? 0));
            $totals[$loan->fundsAccountId] = ($totals[$loan->fundsAccountId] ?? 0.0) + $outstanding;
        }

        return $totals;
    }

    public function totalOutstandingLoans(string $tenantId, ?Carbon $startDate): float
    {
        return round(array_sum($this->outstandingLoanTotals($tenantId, $startDate)), 2);
    }

    public function totalPendingExpenses(string $tenantId, ?Carbon $startDate): float
    {
        return round((float) DB::table('Expense')
            ->where('tenantId', $tenantId)
            ->whereIn('status', self::PENDING_EXPENSE_STATUSES)
            ->when($startDate, fn ($q) => $q->where('date', '>=', $startDate->toDateString()))
            ->sum('amount'), 2);
    }

    /**
     * Outstanding = debt amount minus every linked expense (same rule as ExpenseDebtRepository).
     */
    public function totalOutstandingExpenseDebt(string $tenantId, ?Carbon $startDate): float
    {
        $debts = ExpenseDebt::query()
            ->where('tenantId', $tenantId)
            ->when($startDate, fn ($q) => $q->whereDate('date', '>=', $startDate->toDateString()))
            ->get(['id', 'amount']);

        if ($debts->isEmpty()) {
            return 0.0;
        }

        $paid = DB::table('Expense')
            ->whereIn('expenseDebtId', $debts->pluck('id'))
            ->select('expenseDebtId', DB::raw('SUM(amount) as total'))
            ->groupBy('expenseDebtId')
            ->pluck('total', 'expenseDebtId');

        return round((float) $debts->sum(
            fn (ExpenseDebt $debt) => max(0.0, round((float) $debt->amount - (float) ($paid[$debt->id] ?? 0), 2))
        ), 2);
    }

    /**
     * Paid income per account. Loan repayments are excluded because the outstanding loan amount (E) already reflects them.
     * Payments for a future period are attributed to the Deposit account.
     *
     * @return array<string, float>
     */
    private function paymentTotals(string $tenantId, ?Carbon $startDate, Carbon $asOf, ?string $depositId): array
    {
        $auxPeriods = PaymentAux::query()
            ->selectRaw('paymentId, MAX(year * 12 + month) as period')
            ->groupBy('paymentId');
        $currentPeriod = $asOf->year * 12 + $asOf->month;

        $totals = [];
        PaymentBreakdown::query()
            ->from('PaymentBreakdown as pb')
            ->join('Payment as p', 'p.id', '=', 'pb.paymentId')
            ->leftJoinSub($auxPeriods, 'pa', 'pa.paymentId', '=', 'p.id')
            ->where('p.tenantId', $tenantId)
            ->where('p.status', 'paid')
            ->where('p.code', '!=', PaymentCode::DEBT_REPAYMENT)
            ->where('p.date', '<=', $asOf)
            ->when($startDate, fn ($q) => $q->where('p.date', '>=', $startDate->toDateString()))
            ->select('pb.fundsAccountId', 'pa.period')
            ->selectRaw('SUM(pb.amount) as amount')
            ->groupBy('pb.fundsAccountId', 'pa.period')
            ->get()
            ->each(function ($row) use (&$totals, $currentPeriod, $depositId) {
                $target = ($row->period !== null && (int) $row->period > $currentPeriod && $depositId)
                    ? $depositId
                    : $row->fundsAccountId;
                $totals[$target] = ($totals[$target] ?? 0.0) + (float) $row->amount;
            });

        return $totals;
    }

    /**
     * Paid expenses only: status NULL (legacy) or anything other than pending/unpaid.
     *
     * @return array<string, float>
     */
    private function expenseTotals(string $tenantId, ?Carbon $startDate, Carbon $asOf): array
    {
        return ExpenseSourceOfFunds::query()
            ->from('ExpenseSourceOfFunds as es')
            ->join('Expense as e', 'e.id', '=', 'es.expenseId')
            ->where('e.tenantId', $tenantId)
            ->where('e.date', '<=', $asOf)
            ->when($startDate, fn ($q) => $q->where('e.date', '>=', $startDate->toDateString()))
            ->where(fn ($q) => $q->whereNull('e.status')->orWhereNotIn('e.status', self::PENDING_EXPENSE_STATUSES))
            ->select('es.fundsAccountId')
            ->selectRaw('SUM(es.amount) as amount')
            ->groupBy('es.fundsAccountId')
            ->pluck('amount', 'fundsAccountId')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /**
     * @return array<string, float>
     */
    private function transferTotals(string $tenantId, string $column, ?Carbon $startDate, Carbon $asOf): array
    {
        return FundsTransfer::query()
            ->where('tenantId', $tenantId)
            ->where('date', '<=', $asOf)
            ->when($startDate, fn ($q) => $q->where('date', '>=', $startDate->toDateString()))
            ->select($column)
            ->selectRaw('SUM(amount) as amount')
            ->groupBy($column)
            ->pluck('amount', $column)
            ->map(fn ($v) => (float) $v)
            ->all();
    }
}
