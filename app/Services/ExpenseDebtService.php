<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\ExpenseDebt;
use App\Models\ExpenseSourceOfFunds;
use App\Models\FundsAccount;
use App\Models\Member;
use App\Models\Partner;
use App\Models\User;
use App\Repositories\ExpenseDebtRepository;
use App\Support\Constants;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseDebtService
{
    private const EDITABLE_FIELDS = ['name', 'amount', 'date', 'memberId', 'details'];

    public function __construct(private ExpenseDebtRepository $repository)
    {
    }

    public function create(string $tenantId, array $data, User $user): ExpenseDebt
    {
        $partner = $this->findPartner($tenantId, $data['partnerId']);
        if ($partner->status !== Partner::STATUS_ACTIVE) {
            throw ValidationException::withMessages([
                'partnerId' => 'Partner tidak aktif dan tidak dapat dipilih untuk utang baru.',
            ]);
        }
        $this->findActiveMember($tenantId, $data['memberId'], 'memberId');

        $debt = ExpenseDebt::create([
            'tenantId' => $tenantId,
            'partnerId' => $data['partnerId'],
            'memberId' => $data['memberId'],
            'name' => $data['name'],
            'amount' => round((float) $data['amount'], 2),
            'date' => $data['date'],
            'details' => $data['details'] ?? null,
            'createdBy' => $user->id,
        ]);

        return $this->repository->findItem($tenantId, $debt->id);
    }

    public function update(string $tenantId, string $debtId, array $data): ExpenseDebt
    {
        return DB::transaction(function () use ($tenantId, $debtId, $data) {
            $debt = $this->lockDebt($tenantId, $debtId);

            if (array_key_exists('partnerId', $data) && (string) $data['partnerId'] !== (string) $debt->partnerId) {
                throw ValidationException::withMessages([
                    'partnerId' => 'Partner tidak dapat diubah setelah utang belanja dibuat.',
                ]);
            }

            if (array_key_exists('memberId', $data)) {
                $this->findActiveMember($tenantId, $data['memberId'], 'memberId');
            }

            $summary = $this->paidSummary($debt->id);
            if ($summary['payments'] > 0) {
                $this->assertEditAllowedWithPayments($debt, $data, $summary['paid']);
            }

            $attributes = Arr::only($data, self::EDITABLE_FIELDS);
            if (array_key_exists('amount', $attributes)) {
                $attributes['amount'] = round((float) $attributes['amount'], 2);
            }

            $debt->fill($attributes)->save();

            return $this->repository->findItem($tenantId, $debt->id);
        });
    }

    public function delete(string $tenantId, string $debtId): void
    {
        DB::transaction(function () use ($tenantId, $debtId) {
            $debt = $this->lockDebt($tenantId, $debtId);

            if ($this->paidSummary($debt->id)['payments'] > 0) {
                throw ValidationException::withMessages([
                    'expenseDebtId' => 'Utang belanja sudah memiliki pembayaran. Hapus pembayaran terlebih dahulu.',
                ]);
            }

            $debt->delete();
        });
    }

    /**
     * Records a payment as an Expense linked to the debt. The payload follows the regular expense store shape.
     */
    public function recordPayment(string $tenantId, array $payload, User $user): Expense
    {
        return DB::transaction(function () use ($tenantId, $payload, $user) {
            $debt = $this->lockDebt($tenantId, $payload['expenseDebtId']);
            $amount = round((float) $payload['amount'], 2);

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Jumlah pembayaran harus lebih dari nol.',
                ]);
            }

            $outstanding = $this->outstandingOf($debt);
            if ($outstanding <= 0) {
                throw ValidationException::withMessages([
                    'expenseDebtId' => 'Utang belanja sudah lunas.',
                ]);
            }

            if ($amount > $outstanding) {
                throw ValidationException::withMessages([
                    'amount' => 'Jumlah pembayaran melebihi sisa utang (' . number_format($outstanding, 2, ',', '.') . ').',
                ]);
            }

            $paymentDate = Carbon::parse($payload['date'] ?? now());
            if ($paymentDate->toDateString() < $debt->date->toDateString()) {
                throw ValidationException::withMessages([
                    'date' => 'Tanggal pembayaran tidak boleh sebelum tanggal utang belanja.',
                ]);
            }

            $this->assertFundsAccountAllowsExpenses($tenantId, $payload['fundsAccountId']);

            $expense = Expense::create([
                'title' => $payload['title'],
                'typeId' => $payload['typeId'] ?? null,
                'description' => $payload['description'] ?? null,
                'amount' => $amount,
                'memberId' => $payload['memberId'] ?? null,
                'date' => $payload['date'] ?? now(),
                'tenantId' => $tenantId,
                'treasurerId' => $user->id,
                'status' => $payload['status'] ?? 'paid',
                'expenseDebtId' => $debt->id,
            ]);

            ExpenseSourceOfFunds::create([
                'expenseId' => $expense->id,
                'amount' => $amount,
                'fundsAccountId' => $payload['fundsAccountId'],
            ]);

            return $expense;
        });
    }

    public function deletePayment(Expense $expense): void
    {
        DB::transaction(function () use ($expense) {
            $this->lockDebt($expense->tenantId, $expense->expenseDebtId);

            Expense::query()->whereKey($expense->id)->lockForUpdate()->first()?->delete();
        });
    }

    private function lockDebt(string $tenantId, string $debtId): ExpenseDebt
    {
        $debt = $this->repository->findLockedForTenant($tenantId, $debtId);

        if (!$debt) {
            throw ValidationException::withMessages([
                'expenseDebtId' => 'Utang belanja tidak ditemukan.',
            ]);
        }

        return $debt;
    }

    private function paidSummary(string $debtId): array
    {
        return $this->repository->paymentSummaries([$debtId])[$debtId] ?? ['paid' => 0.0, 'payments' => 0];
    }

    private function outstandingOf(ExpenseDebt $debt): float
    {
        $paid = round($this->paidSummary($debt->id)['paid'], 2);

        return max(0.0, round((float) $debt->amount - $paid, 2));
    }

    private function assertEditAllowedWithPayments(ExpenseDebt $debt, array $data, float $paid): void
    {
        $errors = [];

        if (array_key_exists('amount', $data) && round((float) $data['amount'], 2) < round($paid, 2)) {
            $errors['amount'] = 'Jumlah utang tidak boleh kurang dari total pembayaran (' . number_format($paid, 2, ',', '.') . ').';
        }

        if (array_key_exists('date', $data)) {
            $earliestPayment = $this->repository->earliestPaymentDate($debt->id);
            if ($earliestPayment && Carbon::parse($data['date'])->toDateString() > $earliestPayment->toDateString()) {
                $errors['date'] = 'Tanggal utang tidak boleh setelah tanggal pembayaran pertama.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
    private function findPartner(string $tenantId, string $partnerId): Partner
    {
        $partner = Partner::query()
            ->where('tenantId', $tenantId)
            ->where('id', $partnerId)
            ->first();

        if (!$partner) {
            throw ValidationException::withMessages([
                'partnerId' => 'Partner tidak ditemukan.',
            ]);
        }

        return $partner;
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

    private function assertFundsAccountAllowsExpenses(string $tenantId, string $fundsAccountId): void
    {
        $account = FundsAccount::query()
            ->where('id', $fundsAccountId)
            ->where('tenantId', $tenantId)
            ->where('active', true)
            ->first();

        if (!$account) {
            throw ValidationException::withMessages([
                'fundsAccountId' => 'Invalid or inactive funds account',
            ]);
        }

        if (!$account->allowsExpenses()) {
            throw ValidationException::withMessages([
                'fundsAccountId' => 'Deposit funds cannot be used for expenses',
            ]);
        }
    }
}
