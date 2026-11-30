<?php

namespace App\Services;

use App\Models\FundsAccount;
use App\Models\PaymentBreakdown;
use App\Support\PaymentCode;
use Illuminate\Support\Facades\DB;

class DepositDistributionService
{
    public function __construct(
        private readonly FundsAccountMonthlyTargetService $monthlyTargetService,
    ) {}

    /**
     * Split deposit PaymentBreakdown rows into target-account breakdowns
     * when the payment target month has been reached.
     *
     * @return array<int, array<string, mixed>>
     */
    public function distribute(?string $tenantId = null): array
    {
        $query = FundsAccount::query()
            ->where('isSystem', true)
            ->where('name', FundsAccount::DEPOSIT_NAME);

        if ($tenantId) {
            $query->where('tenantId', $tenantId);
        }

        $results = [];
        foreach ($query->get() as $depositAccount) {
            $results = array_merge($results, $this->distributeForDepositAccount($depositAccount));
        }

        return $results;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function distributeForDepositAccount(FundsAccount $depositAccount): array
    {
        $now = now();
        $currentMonth = (int) $now->format('n');
        $currentYear = (int) $now->format('Y');

        $targetAccounts = FundsAccount::query()
            ->where('tenantId', $depositAccount->tenantId)
            ->where('active', true)
            ->where('isSystem', false)
            ->get();

        if ($targetAccounts->isEmpty()) {
            return [];
        }

        $eligibleBreakdowns = PaymentBreakdown::query()
            ->where('fundsAccountId', $depositAccount->id)
            ->whereHas('payment', fn ($q) => $q
                ->where('tenantId', $depositAccount->tenantId)
                ->where('status', 'paid')
                ->whereIn('code', [PaymentCode::MONTHLY_PAYMENT, PaymentCode::COLLECTIVE_PAYMENT])
                ->whereHas('aux', fn ($a) => $a
                    ->where(function ($p) use ($currentYear, $currentMonth): void {
                        $p->where('year', '<', $currentYear)
                            ->orWhere(fn ($c) => $c->where('year', $currentYear)->where('month', '<=', $currentMonth));
                    })))
            ->with(['payment.aux'])
            ->get();

        $distributed = [];

        foreach ($eligibleBreakdowns as $breakdown) {
            $aux = $breakdown->payment->aux;
            $month = (int) $aux->month;
            $year = (int) $aux->year;
            $memberGroupId = $aux->groupId;

            $applicableAccounts = $targetAccounts->filter(
                fn (FundsAccount $account) => $account->appliesToGroup($memberGroupId)
            );

            $amounts = $this->monthlyTargetService->amountsForPeriod($applicableAccounts, $month, $year);
            $accountsWithTargets = $applicableAccounts->filter(
                fn (FundsAccount $a) => ($amounts[$a->id] ?? 0) > 0
            )->values();

            $totalMonthly = $accountsWithTargets->sum(
                fn (FundsAccount $a) => $amounts[$a->id] ?? 0
            );

            if ($totalMonthly <= 0 || $accountsWithTargets->isEmpty()) {
                continue;
            }

            $entry = DB::transaction(function () use (
                $breakdown,
                $accountsWithTargets,
                $amounts,
                $totalMonthly
            ) {
                $remaining = (float) $breakdown->amount;
                $accounts = [];

                foreach ($accountsWithTargets as $index => $account) {
                    $shareAmount = $amounts[$account->id] ?? 0;
                    $isLast = $index === $accountsWithTargets->count() - 1;
                    $share = $isLast
                        ? $remaining
                        : round($breakdown->amount * ($shareAmount / $totalMonthly), 2);

                    if ($share <= 0) {
                        continue;
                    }

                    $remaining -= $share;

                    PaymentBreakdown::create([
                        'paymentId' => $breakdown->paymentId,
                        'amount' => $share,
                        'fundsAccountId' => $account->id,
                        'notes' => 'Distributed from deposit',
                    ]);

                    $accounts[] = $account->name;
                }

                $amount = $breakdown->amount;
                $paymentId = $breakdown->paymentId;
                $breakdown->delete();

                return [
                    'paymentId' => $paymentId,
                    'amount' => $amount,
                    'accounts' => $accounts,
                ];
            });

            $distributed[] = $entry;
        }

        return $distributed;
    }
}
