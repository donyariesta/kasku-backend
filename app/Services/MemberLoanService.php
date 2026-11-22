<?php

namespace App\Services;

use App\Models\FundsAccount;
use App\Models\Member;
use App\Models\MemberLoan;
use App\Models\Payment;
use App\Models\PaymentBreakdown;
use App\Models\User;
use App\Repositories\MemberLoanRepository;
use App\Support\Constants;
use App\Support\PaymentCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MemberLoanService
{
    public function __construct(private MemberLoanRepository $repository)
    {
    }

    public function issue(string $tenantId, array $data, User $user): MemberLoan
    {
        return DB::transaction(function () use ($tenantId, $data, $user) {
            $debtor = $this->findActiveMember($tenantId, $data['debtorMemberId'], 'debtorMemberId');
            $approver = $this->findActiveMember($tenantId, $data['approverMemberId'], 'approverMemberId');

            if ($debtor->id === $approver->id) {
                throw ValidationException::withMessages([
                    'approverMemberId' => 'Approver must be a different member from the debtor.',
                ]);
            }

            $account = FundsAccount::query()
                ->where('tenantId', $tenantId)
                ->where('id', $data['fundsAccountId'])
                ->first();

            if (!$account || !$account->active || $account->isDeposit()) {
                throw ValidationException::withMessages([
                    'fundsAccountId' => 'Loan source must be an active funds account other than Deposit.',
                ]);
            }

            return MemberLoan::create([
                'tenantId' => $tenantId,
                'debtorMemberId' => $debtor->id,
                'approverMemberId' => $approver->id,
                'fundsAccountId' => $account->id,
                'amount' => round((float) $data['amount'], 2),
                'loanDate' => $data['loanDate'],
                'isPublic' => (bool) ($data['isPublic'] ?? false),
                'createdBy' => $user->id,
                'notes' => $data['notes'] ?? null,
            ]);
        });
    }

    public function update(string $tenantId, string $loanId, array $data): MemberLoan
    {
        return DB::transaction(function () use ($tenantId, $loanId, $data) {
            $loan = $this->repository->findLockedForTenant($tenantId, $loanId);
            if (!$loan) {
                throw ValidationException::withMessages(['loan' => 'Loan not found.']);
            }

            $loan->fill(collect($data)->only(['isPublic', 'notes'])->all());
            $loan->save();

            return $loan;
        });
    }

    public function repay(string $tenantId, string $loanId, array $data, User $user): Payment
    {
        return DB::transaction(function () use ($tenantId, $loanId, $data, $user) {
            $loan = $this->repository->findLockedForTenant($tenantId, $loanId);
            if (!$loan) {
                throw ValidationException::withMessages(['loanId' => 'Loan not found.']);
            }
            if (isset($data['memberId']) && $data['memberId'] !== $loan->debtorMemberId) {
                throw ValidationException::withMessages(['memberId' => 'Repayment member must be the loan debtor.']);
            }
            if (isset($data['fundsAccountId']) && $data['fundsAccountId'] !== $loan->fundsAccountId) {
                throw ValidationException::withMessages([
                    'fundsAccountId' => 'Repayment funds account must be the loan source of funds.',
                ]);
            }

            $amount = round((float) $data['amount'], 2);
            $remaining = round((float) $loan->amount - $this->repository->repaidAmount($loan->id), 2);

            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'Repayment amount must be greater than zero.']);
            }
            if ($amount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => "Repayment exceeds the remaining balance of {$remaining}.",
                ]);
            }

            $payment = Payment::create([
                'memberId' => $loan->debtorMemberId,
                'payorAlias' => $data['payorAlias'] ?? null,
                'amount' => $amount,
                'date' => $data['date'] ?? now(),
                'tenantId' => $tenantId,
                'treasurerId' => $user->id,
                'status' => 'paid',
                'code' => PaymentCode::DEBT_REPAYMENT,
                'notes' => $data['notes'] ?? null,
                'loanId' => $loan->id,
            ]);

            PaymentBreakdown::create([
                'paymentId' => $payment->id,
                'amount' => $amount,
                'fundsAccountId' => $loan->fundsAccountId,
                'notes' => $data['notes'] ?? null,
                'memberId' => $loan->debtorMemberId,
            ]);

            return $payment;
        });
    }

    public function deleteRepayment(string $tenantId, string $paymentId): void
    {
        DB::transaction(function () use ($tenantId, $paymentId) {
            $payment = Payment::query()
                ->where('tenantId', $tenantId)
                ->where('id', $paymentId)
                ->where('code', PaymentCode::DEBT_REPAYMENT)
                ->whereNotNull('loanId')
                ->first();

            if (!$payment) {
                throw ValidationException::withMessages(['payment' => 'Repayment not found.']);
            }

            // Lock the parent loan so concurrent repayments see the deletion.
            $this->repository->findLockedForTenant($tenantId, $payment->loanId);

            PaymentBreakdown::query()->where('paymentId', $payment->id)->delete();
            $payment->delete();
        });
    }

    public function delete(string $tenantId, string $loanId): void
    {
        DB::transaction(function () use ($tenantId, $loanId) {
            $loan = $this->repository->findLockedForTenant($tenantId, $loanId);
            if (!$loan) {
                throw ValidationException::withMessages(['loan' => 'Loan not found.']);
            }
            if ($this->repository->repaidAmount($loan->id) > 0) {
                throw ValidationException::withMessages([
                    'loan' => 'Loan has repayments. Delete the repayments before deleting the loan.',
                ]);
            }

            $loan->delete();
        });
    }

    private function findActiveMember(string $tenantId, string $memberId, string $field): Member
    {
        $member = Member::query()
            ->where('tenantId', $tenantId)
            ->where('id', $memberId)
            ->first();

        if (!$member || $member->status !== Constants::STATUS_ACTIVE) {
            throw ValidationException::withMessages([$field => 'Member must be an active member of this tenant.']);
        }

        return $member;
    }
}
