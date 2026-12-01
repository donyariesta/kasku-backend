<?php

namespace App\Services;

use App\Models\FundsAccount;
use App\Models\Payment;
use App\Models\PaymentBreakdown;
use App\Repositories\FundsAccountRepository;
use App\Repositories\PaymentRepository;
use DomainException;

class PaymentSettlementService
{
    public const NOTES_TARGET = 'Pelunasan';
    public const NOTES_EXCESS = 'Pelunasan Kekurangan';

    public function __construct(
        private readonly FundsAccountRepository $fundsAccountRepository,
        private readonly PaymentRepository $paymentRepository,
        private readonly FundsAccountMonthlyTargetService $monthlyTargetService,
    ) {}

    /**
     * Settle the owed amount of partially paid members by spreading it over the
     * funds accounts' effective monthly targets (public first, then private).
     * Excess goes to the default funds account. Must run inside a transaction.
     *
     * @param  array<int, array{memberId: string, amountOwed: numeric}>  $oweMembers
     *
     * @throws DomainException
     */
    public function settle(Payment $payment, string $tenantId, int $year, int $month, ?string $groupId, array $oweMembers): void
    {
        if ($oweMembers === []) {
            return;
        }

        $accounts = $this->fundsAccountRepository->getSettlementAccounts($tenantId, $groupId)
            ->sortBy(fn (FundsAccount $a) => [$a->groupId === null ? 0 : 1, $a->name])
            ->values();
        $targets = $this->monthlyTargetService->amountsForPeriod($accounts, $month, $year);
        $depositId = $this->fundsAccountRepository->getDepositFundsAccountId($tenantId);

        // [fundsAccountId|notes => cents]
        $paymentRows = [];

        foreach ($oweMembers as $oweMember) {
            $record = $this->paymentRepository->getPaymentMemberRecord($tenantId, $oweMember['memberId'], $year, $month);
            if (!$record) {
                throw new DomainException("Member {$oweMember['memberId']} has no payment for this period");
            }

            $owed = $this->toCents($oweMember['amountOwed']);
            if ($owed <= 0) {
                continue;
            }

            $paid = [];
            foreach ($record->paymentBreakdown ?? [] as $row) {
                $paid[$row['fundsAccountId']] = ($paid[$row['fundsAccountId']] ?? 0) + $this->toCents($row['amount']);
            }

            $allocations = $this->allocate($owed, $paid, $accounts, $targets, $depositId, $tenantId, $groupId);

            $breakdown = $record->paymentBreakdown ?? [];
            foreach ($allocations as $key => $cents) {
                $paymentRows[$key] = ($paymentRows[$key] ?? 0) + $cents;
                [$accountId] = explode('|', $key);
                $breakdown = $this->mergeBreakdown($breakdown, $accountId, $cents);
            }

            $record->paymentBreakdown = $breakdown;
            $record->amount += $owed / 100;
            $record->save();
        }

        foreach ($paymentRows as $key => $cents) {
            [$accountId, $notes] = explode('|', $key, 2);
            PaymentBreakdown::create([
                'paymentId' => $payment->id,
                'amount' => $cents / 100,
                'fundsAccountId' => $accountId,
                'notes' => $notes,
            ]);
        }
    }

    /**
     * @param  array<string, int>  $paid
     * @return array<string, int> "fundsAccountId|notes" => cents
     */
    private function allocate(int $owed, array $paid, $accounts, array $targets, string $depositId, string $tenantId, ?string $groupId): array
    {
        $paidAccountIds = array_keys(array_filter($paid, fn ($cents) => $cents > 0));
        if ($paidAccountIds !== [] && array_diff($paidAccountIds, [$depositId]) === []) {
            return [$depositId . '|' . self::NOTES_TARGET => $owed];
        }

        $allocations = [];
        $remaining = $owed;

        foreach ($accounts as $account) {
            if ($remaining <= 0) {
                break;
            }
            $shortfall = max(0, $this->toCents($targets[$account->id] ?? 0) - ($paid[$account->id] ?? 0));
            $take = min($shortfall, $remaining);
            if ($take > 0) {
                $allocations[$account->id . '|' . self::NOTES_TARGET] = $take;
                $remaining -= $take;
            }
        }

        if ($remaining > 0) {
            $default = $this->fundsAccountRepository->getDefaultFundsAccount($tenantId);
            if (!$default || !$default->active || $default->isDeposit() || !$default->appliesToGroup($groupId)) {
                throw new DomainException('A valid default funds account is required to record the excess amount');
            }
            $allocations[$default->id . '|' . self::NOTES_EXCESS] = $remaining;
        }

        return $allocations;
    }

    private function mergeBreakdown(array $breakdown, string $accountId, int $cents): array
    {
        foreach ($breakdown as $i => $row) {
            if ($row['fundsAccountId'] === $accountId) {
                $breakdown[$i]['amount'] = ($this->toCents($row['amount']) + $cents) / 100;

                return $breakdown;
            }
        }

        $breakdown[] = ['amount' => $cents / 100, 'fundsAccountId' => $accountId];

        return $breakdown;
    }

    private function toCents(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}
