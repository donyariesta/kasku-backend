<?php

namespace App\Services;

use App\Models\FundsAccount;
use App\Models\FundsAccountMonthlyTarget;
use App\Models\Member;
use App\Models\PaymentMember;
use App\Models\Whitelisted;
use App\Repositories\PaymentRepository;
use App\Repositories\SettingRepository;
use App\Support\Constants;
use App\Support\PaymentCode;
use App\Support\TypeCode;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    public function __construct(
        private readonly FundsAccountBalanceCalculator $calculator,
        private readonly PaymentRepository $paymentRepository,
        private readonly SettingRepository $settingRepository,
        private readonly CollectionTargetService $collectionTargets,
    ) {
    }

    /** Section A: [fd1]-[fd8] */
    public function financialOverview(string $tenantId): array
    {
        $start = $this->collectionStartDate($tenantId);
        $balances = $this->calculator->balances($tenantId, $start);

        $public = $this->calculator->sumBalances($balances, fn ($a) => $a['isPublic']);
        $private = $this->calculator->sumBalances($balances, fn ($a) => $a['isPrivate']);
        $deposit = $this->calculator->sumBalances($balances, fn ($a) => $a['isDeposit']);

        return [
            'collectionStartDate' => $start?->toDateString(),
            'updatedAt' => $this->latestUpdate($tenantId, $start),
            'publicBalance' => $public,
            'privateBalance' => $private,
            'depositBalance' => $deposit,
            'totalBalance' => round($public + $private + $deposit, 2),
            'memberLoanOutstanding' => $this->calculator->totalOutstandingLoans($tenantId, $start),
            'pendingExpenses' => $this->calculator->totalPendingExpenses($tenantId, $start),
            'expenseDebtOutstanding' => $this->calculator->totalOutstandingExpenseDebt($tenantId, $start),
        ];
    }

    /** Section D: [l1], [l2] */
    public function fundAccountDetails(string $tenantId): array
    {
        $balances = $this->calculator->balances($tenantId, $this->collectionStartDate($tenantId));
        $format = fn (Collection $items) => $items
            ->filter(fn ($a) => $a['active'] || abs($a['balance']) > 0)
            ->map(fn ($a) => ['id' => $a['id'], 'name' => $a['name'], 'balance' => $a['balance']])
            ->values()
            ->all();

        return [
            'publicAccounts' => $format($balances->filter(fn ($a) => $a['isPublic'])),
            'privateAccounts' => $format($balances->filter(fn ($a) => $a['isPrivate'])),
        ];
    }

    /** Section B: [fp1]-[fp8] */
    public function currentPeriodOverview(string $tenantId): array
    {
        $now = Carbon::now();
        $year = $now->year;
        $month = $now->month;

        $kpi = collect($this->paymentRepository->getKPI($tenantId, $year, $month));
        $totalMembers = (int) $kpi->sum('numberOfMember');
        $whitelisted = (int) $kpi->sum('numberOfWaitlisted');
        $targetMembers = (int) $kpi->sum('target');

        $targetPerMember = $this->publicTargetByPeriod($tenantId, [$this->periodKey($year, $month)])[$this->periodKey($year, $month)] ?? 0.0;
        $targetIncome = round($targetPerMember * $targetMembers, 2);
        $income = $this->collectedByPeriod($tenantId, $this->periodKey($year, $month), $this->periodKey($year, $month))[$this->periodKey($year, $month)] ?? 0.0;

        $expense = (float) DB::table('Expense')
            ->where('tenantId', $tenantId)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', FundsAccountBalanceCalculator::PENDING_EXPENSE_STATUSES))
            ->whereBetween('date', [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()])
            ->sum('amount');

        return [
            'period' => ['year' => $year, 'month' => $month],
            'totalMembers' => $totalMembers,
            'whitelistedMembers' => $whitelisted,
            'targetMembers' => $targetMembers,
            'targetIncome' => $targetIncome,
            'income' => round($income, 2),
            'expense' => round($expense, 2),
            'remainingTarget' => round($targetIncome - $income, 2),
            'achievementPercentage' => $targetIncome > 0 ? $this->percentage($income, $targetIncome) : 100.0,
        ];
    }

    /** Section C: [fl1]-[fl3] */
    public function historicalPerformance(string $tenantId): array
    {
        $start = $this->collectionStartDate($tenantId);
        $empty = [
            'periodCount' => 0,
            'uncollectedIncome' => 0.0,
            'failedPayments' => 0,
            'collectionPercentage' => 0.0,
            'targetIncome' => 0.0,
            'collectedIncome' => 0.0,
        ];
        $now = Carbon::now();
        $current = $this->periodKey($now->year, $now->month);

        if (!$start || $this->periodKey($start->year, $start->month) >= $current) {
            return $empty;
        }

        $first = $this->periodKey($start->year, $start->month);
        $last = $current - 1;
        $periods = range($first, $last);

        $groupMembers = Member::query()
            ->where('tenantId', $tenantId)
            ->where('status', 'active')
            ->whereNotNull('groupId')
            ->pluck('groupId', 'id');
        $inactiveMembers = Member::query()
            ->where('tenantId', $tenantId)
            ->where('status', '!=', 'active')
            ->whereNotNull('groupId')
            ->pluck('groupId', 'id');
        $vacant = $this->whitelistRanges($tenantId, true);
        $whitelisted = $this->whitelistRanges($tenantId, false);
        $perMember = $this->publicTargetByPeriod($tenantId, $periods);
        $collected = $this->collectedByPeriod($tenantId, $first, $last);
        $paidByMemberPeriod = $this->publicPaidByMemberPeriod($tenantId, $first, $last);

        $targetTotal = 0.0;
        $collectedTotal = 0.0;
        $uncollected = 0.0;
        $failed = 0;

        foreach ($periods as $period) {
            $lastDate = $this->periodEnd($period);
            $perGroup = [];
            $paidPerGroup = [];
            $obligation = $perMember[$period] ?? 0.0;

            foreach ($groupMembers as $memberId => $groupId) {
                if ($this->covers($vacant[$memberId] ?? [], $lastDate)) {
                    continue;
                }
                if ($this->covers($whitelisted[$memberId] ?? [], $lastDate)) {
                    $perGroup[$groupId] = $perGroup[$groupId] ?? 0;
                    continue;
                }
                $perGroup[$groupId] = ($perGroup[$groupId] ?? 0) + 1;

                if (($paidByMemberPeriod[$memberId][$period] ?? 0.0) > 0) {
                    $paidPerGroup[$groupId] = ($paidPerGroup[$groupId] ?? 0) + 1;
                }
            }

            // Inactive members are not part of the target, but their payments still count as paid.
            foreach ($inactiveMembers as $memberId => $groupId) {
                if (($paidByMemberPeriod[$memberId][$period] ?? 0.0) > 0) {
                    $paidPerGroup[$groupId] = ($paidPerGroup[$groupId] ?? 0) + 1;
                }
            }

            $config = $this->collectionTargets->resolveForPeriod($tenantId, $this->periodYear($period), $this->periodMonth($period));
            $targetMembers = 0;
            foreach ($perGroup as $groupId => $n) {
                $groupTarget = $this->collectionTargets->targetMembers($n, $config);
                $targetMembers += $groupTarget;
                if ($obligation > 0) {
                    $failed += max(0, $groupTarget - ($paidPerGroup[$groupId] ?? 0));
                }
            }
            $periodTarget = $obligation * $targetMembers;
            $periodCollected = ($targetMembers > 0) ? ($collected[$period] ?? 0.0) :  0.0;

            $targetTotal += $periodTarget;
            $collectedTotal += $periodCollected;
            $uncollected += $periodTarget - $periodCollected;
        }

        return [
            'periodCount' => count($periods),
            'uncollectedIncome' => round($uncollected, 2),
            'failedPayments' => $failed,
            'collectionPercentage' => $targetTotal > 0 || $periods === []
                ? $this->percentage($collectedTotal, $targetTotal)
                : 100.0,
            'targetIncome' => round($targetTotal, 2),
            'collectedIncome' => round($collectedTotal, 2),
        ];
    }

    public function collectionStartDate(string $tenantId): ?Carbon
    {
        $value = $this->settingRepository->getSetting($tenantId, Constants::SETTING_PAYMENT_COLLECTION_STARTDATE);

        return $value ? Carbon::parse($value)->startOfDay() : null;
    }

    public function percentage(float $numerator, float $denominator): float
    {
        return $denominator > 0 ? round(($numerator / $denominator) * 100, 2) : 0.0;
    }

    private function periodKey(int $year, int $month): int
    {
        return $year * 12 + $month;
    }

    private function periodYear(int $period): int
    {
        return intdiv($period - 1, 12);
    }

    private function periodMonth(int $period): int
    {
        return $period - $this->periodYear($period) * 12;
    }

    private function periodEnd(int $period): string
    {
        return Carbon::create($this->periodYear($period), $this->periodMonth($period), 1)->endOfMonth()->toDateString();
    }

    /**
     * Latest of Payment.date, Expense.date (no audit timestamps exist) and
     * createdAt/updatedAt of FundsTransfer, ExpenseDebt and MemberLoan.
     */
    private function latestUpdate(string $tenantId, ?Carbon $start): ?string
    {
        $candidates = [
            DB::table('Payment')->where('tenantId', $tenantId)->max('date'),
            DB::table('Expense')->where('tenantId', $tenantId)->max('date'),
        ];
        foreach (['FundsTransfer', 'ExpenseDebt', 'MemberLoan'] as $table) {
            $candidates[] = DB::table($table)->where('tenantId', $tenantId)->max('createdAt');
            $candidates[] = DB::table($table)->where('tenantId', $tenantId)->max('updatedAt');
        }

        $latest = collect($candidates)
            ->filter()
            ->map(fn ($value) => Carbon::parse($value, 'UTC'))
            ->sortDesc()
            ->first();

        return $latest?->setTimezone(config('app.timezone'))->toIso8601String();
    }

    /**
     * Sum of monthly targets of active public accounts effective at the first day of each period.
     *
     * @param array<int> $periods
     * @return array<int, float>
     */
    private function publicTargetByPeriod(string $tenantId, array $periods): array
    {
        $accountIds = FundsAccount::query()
            ->where('tenantId', $tenantId)
            ->whereNull('groupId')
            ->where('active', true)
            ->where(fn ($q) => $q->where('isSystem', false)->orWhere('name', '!=', FundsAccount::DEPOSIT_NAME))
            ->pluck('id');

        $targets = FundsAccountMonthlyTarget::query()
            ->whereIn('fundsAccountId', $accountIds)
            ->orderBy('effectiveDate')
            ->get(['fundsAccountId', 'amount', 'effectiveDate'])
            ->groupBy('fundsAccountId');

        $result = [];
        foreach ($periods as $period) {
            $asOf = sprintf('%04d-%02d-01', $this->periodYear($period), $this->periodMonth($period));
            $sum = 0.0;
            foreach ($targets as $rows) {
                $applicable = $rows->filter(fn ($r) => Carbon::parse($r->effectiveDate)->toDateString() <= $asOf)->last();
                $sum += $applicable ? (float) $applicable->amount : 0.0;
            }
            $result[$period] = $sum;
        }

        return $result;
    }

    /**
     * Paid MONTHLY/COLLECTIVE payment amounts that went to public accounts, by period (PaymentAux).
     *
     * @return array<int, float>
     */
    private function collectedByPeriod(string $tenantId, int $from, int $to): array
    {
        $auxPeriods = DB::table('PaymentAux')
            ->selectRaw('paymentId, MAX(year * 12 + month) as period')
            ->groupBy('paymentId');

        return DB::table('PaymentBreakdown as pb')
            ->join('Payment as p', 'p.id', '=', 'pb.paymentId')
            ->joinSub($auxPeriods, 'pa', 'pa.paymentId', '=', 'p.id')
            ->join('FundsAccount as fa', 'fa.id', '=', 'pb.fundsAccountId')
            ->where('p.tenantId', $tenantId)
            ->whereIn('p.code', [PaymentCode::MONTHLY_PAYMENT, PaymentCode::COLLECTIVE_PAYMENT])
            ->whereNull('fa.groupId')
            ->whereBetween('pa.period', [$from, $to])
            ->groupBy('pa.period')
            ->selectRaw('pa.period as period, SUM(pb.amount) as amount')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->period => (float) $row->amount])
            ->all();
    }

    /**
     * Per member and period, the part of PaymentMember.amount that is not recorded against a non-public account.
     *
     * @return array<string, array<int, float>>
     */
    private function publicPaidByMemberPeriod(string $tenantId, int $from, int $to): array
    {
        $nonPublic = FundsAccount::query()
            ->where('tenantId', $tenantId)
            ->where(fn ($q) => $q->whereNotNull('groupId')->orWhere(fn ($d) => $d->where('isSystem', true)->where('name', FundsAccount::DEPOSIT_NAME)))
            ->pluck('id')
            ->flip();

        $result = [];
        PaymentMember::query()
            ->from('PaymentMember as pm')
            ->join('Payment as p', 'p.id', '=', 'pm.paymentId')
            ->where('pm.tenantId', $tenantId)
            ->whereRaw('(pm.year * 12 + pm.month) BETWEEN ? AND ?', [$from, $to])
            ->select('pm.memberId', 'pm.year', 'pm.month', 'pm.amount', 'pm.paymentBreakdown')
            ->cursor()
            ->each(function ($row) use (&$result, $nonPublic) {
                $nonPublicAmount = collect($row->paymentBreakdown ?? [])
                    ->filter(fn ($item) => isset($nonPublic[$item['fundsAccountId'] ?? null]))
                    ->sum(fn ($item) => (float) ($item['amount'] ?? 0));
                $period = $this->periodKey((int) $row->year, (int) $row->month);
                $result[$row->memberId][$period] = ($result[$row->memberId][$period] ?? 0.0)
                    + max(0.0, (float) $row->amount - $nonPublicAmount);
            });

        return $result;
    }

    /**
     * @return array<string, array<int, array{from: string, to: ?string}>>
     */
    private function whitelistRanges(string $tenantId, bool $vacant): array
    {
        $rows = Whitelisted::query()
            ->from('Whitelisted as w')
            ->join('Type as t', 't.id', '=', 'w.typeId')
            ->where('w.tenantId', $tenantId)
            ->where(function ($q) use ($vacant) {
                $isVacant = fn ($s) => $s->where('t.isSystem', true)->where('t.code', TypeCode::MEMBER_VACANT);
                $vacant ? $isVacant($q) : $q->whereNot(fn ($s) => $isVacant($s));
            })
            ->get(['w.memberId', 'w.dateFrom', 'w.dateTo']);

        $ranges = [];
        foreach ($rows as $row) {
            $ranges[$row->memberId][] = [
                'from' => Carbon::parse($row->dateFrom)->toDateString(),
                'to' => $row->dateTo ? Carbon::parse($row->dateTo)->toDateString() : null,
            ];
        }

        return $ranges;
    }

    /** Same overlap rule as getKPI: dateFrom <= lastDate AND (dateTo IS NULL OR dateTo >= lastDate). */
    private function covers(array $ranges, string $lastDate): bool
    {
        foreach ($ranges as $range) {
            if ($range['from'] <= $lastDate && ($range['to'] === null || $range['to'] >= $lastDate)) {
                return true;
            }
        }

        return false;
    }
}
