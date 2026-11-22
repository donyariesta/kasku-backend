<?php

namespace Tests\Feature;

use App\Http\Middleware\ApiTokenAuth;
use App\Models\Expense;
use App\Models\FundsAccount;
use App\Models\Member;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ExpenseDebtService;
use App\Services\PartnerService;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ExpenseDebtServiceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private Member $member;
    private FundsAccount $account;
    private string $partnerId;
    private ExpenseDebtService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['name' => 'T1', 'slug' => 't1']);
        $this->user = User::create(['username' => 'u1', 'password' => 'x', 'tenantId' => $this->tenant->id, 'role' => Roles::TENANT_ADMIN]);
        $this->member = Member::create(['name' => 'Budi', 'houseNumber' => 'A1', 'tenantId' => $this->tenant->id, 'status' => 'active']);
        $this->account = FundsAccount::create(['name' => 'Kas', 'tenantId' => $this->tenant->id, 'active' => true]);
        FundsAccount::create(['name' => FundsAccount::DEPOSIT_NAME, 'tenantId' => $this->tenant->id, 'active' => true, 'isSystem' => true]);
        $this->partnerId = app(PartnerService::class)->create($this->tenant->id, [
            'name' => 'Toko Maju',
            'address' => 'Jl. Rahasia 1',
        ])->id;
        $this->service = app(ExpenseDebtService::class);
    }

    private function createDebt(float $amount = 100000): string
    {
        return $this->service->create($this->tenant->id, [
            'partnerId' => $this->partnerId,
            'memberId' => $this->member->id,
            'name' => 'Belanja beras',
            'amount' => $amount,
            'date' => '2026-02-03',
        ], $this->user)->id;
    }

    private function pay(string $debtId, float $amount, string $date = '2026-02-05'): Expense
    {
        return $this->service->recordPayment($this->tenant->id, [
            'expenseDebtId' => $debtId,
            'title' => 'Bayar utang beras',
            'amount' => $amount,
            'memberId' => $this->member->id,
            'date' => $date,
            'fundsAccountId' => $this->account->id,
        ], $this->user);
    }

    public function test_creating_debt_creates_no_expense(): void
    {
        $this->createDebt();

        $this->assertSame(0, Expense::count());
    }

    public function test_payment_creates_linked_paid_expense_and_reduces_outstanding(): void
    {
        $debtId = $this->createDebt(100000);

        $expense = $this->pay($debtId, 40000);

        $this->assertSame($debtId, $expense->expenseDebtId);
        $this->assertSame('paid', $expense->status);
        $debt = app(\App\Repositories\ExpenseDebtRepository::class)->findItem($this->tenant->id, $debtId);
        $this->assertSame(60000.0, $debt->outstandingAmount);
    }

    public function test_overpayment_is_rejected_without_rows(): void
    {
        $debtId = $this->createDebt(100000);

        try {
            $this->pay($debtId, 150000);
            $this->fail('Overpayment should be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertSame(0, Expense::count());
    }

    public function test_linked_expense_status_toggle_is_allowed(): void
    {
        $expense = $this->pay($this->createDebt(100000), 40000);

        $expense->update(['status' => 'pending']);

        $this->assertSame('pending', $expense->fresh()->status);
    }

    public function test_pending_linked_expense_still_counts_as_paid(): void
    {
        $debtId = $this->createDebt(100000);
        $expense = $this->pay($debtId, 40000);
        $expense->update(['status' => 'unpaid']);

        $debt = app(\App\Repositories\ExpenseDebtRepository::class)->findItem($this->tenant->id, $debtId);
        $this->assertSame(60000.0, $debt->outstandingAmount);
    }

    public function test_partner_can_be_updated_and_deleted_only_without_debts(): void
    {
        $partners = app(PartnerService::class);

        $updated = $partners->update($this->tenant->id, $this->partnerId, ['name' => 'Toko Baru', 'address' => null]);
        $this->assertSame('Toko Baru', $updated->name);
        $this->assertNull($updated->address);

        $this->createDebt(100000);
        try {
            $partners->delete($this->tenant->id, $this->partnerId);
            $this->fail('Partner with debts should not be deletable.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('partnerId', $e->errors());
        }

        $freePartner = $partners->create($this->tenant->id, ['name' => 'Toko Kosong']);
        $partners->delete($this->tenant->id, $freePartner->id);
        $this->assertNull(\App\Models\Partner::find($freePartner->id));
    }

    public function test_inactive_partner_cannot_be_used_for_new_debt(): void
    {
        app(PartnerService::class)->update($this->tenant->id, $this->partnerId, ['status' => 'inactive']);

        $this->expectException(ValidationException::class);
        $this->createDebt(100000);
    }

    public function test_partner_of_existing_debt_cannot_change(): void
    {
        $debtId = $this->createDebt(100000);
        $otherPartner = app(PartnerService::class)->create($this->tenant->id, ['name' => 'Toko Lain']);

        $this->expectException(ValidationException::class);
        $this->service->update($this->tenant->id, $debtId, ['partnerId' => $otherPartner->id]);
    }

    public function test_amount_edit_is_allowed_only_when_not_below_paid_total(): void
    {
        $debtId = $this->createDebt(100000);
        $this->pay($debtId, 40000);

        $debt = $this->service->update($this->tenant->id, $debtId, ['amount' => 50000]);
        $this->assertSame(50000.0, (float) $debt->amount);

        try {
            $this->service->update($this->tenant->id, $debtId, ['amount' => 30000]);
            $this->fail('Amount below paid total should be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
    }

    public function test_payment_before_debt_date_is_rejected(): void
    {
        $debtId = $this->createDebt(100000);

        $this->expectException(ValidationException::class);
        $this->pay($debtId, 40000, '2026-02-01');
    }

    public function test_debt_date_cannot_move_after_existing_payment(): void
    {
        $debtId = $this->createDebt(100000);
        $this->pay($debtId, 40000, '2026-02-05');

        $this->expectException(ValidationException::class);
        $this->service->update($this->tenant->id, $debtId, ['date' => '2026-02-10']);
    }

    public function test_debt_with_payments_cannot_be_deleted(): void
    {
        $debtId = $this->createDebt(100000);
        $this->pay($debtId, 40000);

        try {
            $this->service->delete($this->tenant->id, $debtId);
            $this->fail('Debt with payments should not be deletable.');
        } catch (ValidationException) {
        }

        $this->assertNotNull(\App\Models\ExpenseDebt::find($debtId));
    }

    public function test_public_report_includes_debts_and_omits_partner_address(): void
    {
        $debtId = $this->createDebt(100000);
        $this->pay($debtId, 40000, '2026-02-05');

        $response = $this->getJson('/api/public/reports/t1?month=2&year=2026');

        $response->assertOk();
        $response->assertJsonFragment(['partnerName' => 'Toko Maju']);
        $this->assertArrayHasKey('utangBelanja', $response->json('financialSummary'));
        $this->assertArrayHasKey('expenseDebtTransactions', $response->json('transactions'));
        $response->assertJsonMissing(['address' => 'Jl. Rahasia 1']);
    }

    public function test_member_role_cannot_access_debt_endpoints(): void
    {
        $member = User::create(['username' => 'm1', 'password' => 'x', 'tenantId' => $this->tenant->id, 'role' => Roles::MEMBER]);

        $response = $this->withoutMiddleware(ApiTokenAuth::class)
            ->actingAs($member)
            ->getJson('/api/expense-debts');

        $response->assertForbidden();

        $partnerResponse = $this->withoutMiddleware(ApiTokenAuth::class)
            ->actingAs($member)
            ->putJson('/api/partners/' . $this->partnerId, ['name' => 'Hacked']);
        $partnerResponse->assertForbidden();

        $this->withoutMiddleware(ApiTokenAuth::class)
            ->actingAs($member)
            ->deleteJson('/api/partners/' . $this->partnerId)
            ->assertForbidden();
    }

    public function test_public_report_includes_debts_and_never_exposes_partner_address(): void
    {
        $partner = app(PartnerService::class)->create($this->tenant->id, ['name' => 'Toko Alamat', 'address' => 'Jl. Rahasia 9']);
        $debt = $this->service->create($this->tenant->id, [
            'partnerId' => $partner->id,
            'memberId' => $this->member->id,
            'name' => 'Belanja',
            'amount' => 50000,
            'date' => '2026-02-03',
        ], $this->user);
        $this->pay($debt->id, 10000, '2026-02-05');

        $response = $this->getJson('/api/public/reports/t1?month=2&year=2026');

        $response->assertOk();
        $response->assertJsonFragment(['expenseDebtId' => $debt->id]);
        $response->assertJsonMissing(['address' => 'Jl. Rahasia 9']);
    }
}
