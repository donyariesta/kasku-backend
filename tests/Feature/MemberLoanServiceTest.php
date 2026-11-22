<?php

namespace Tests\Feature;

use App\Models\FundsAccount;
use App\Models\Member;
use App\Models\MemberLoan;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\MemberLoanRepository;
use App\Services\MemberLoanService;
use App\Support\PaymentCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MemberLoanServiceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private Member $debtor;
    private Member $approver;
    private FundsAccount $account;
    private MemberLoanService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['name' => 'T1', 'slug' => 't1']);
        $this->user = User::create(['username' => 'u1', 'password' => 'x', 'tenantId' => $this->tenant->id]);
        $this->debtor = Member::create(['name' => 'Budi', 'houseNumber' => 'A1', 'tenantId' => $this->tenant->id, 'status' => 'active']);
        $this->approver = Member::create(['name' => 'Ani', 'houseNumber' => 'A2', 'tenantId' => $this->tenant->id, 'status' => 'active']);
        $this->account = FundsAccount::create(['name' => 'Kas', 'tenantId' => $this->tenant->id, 'active' => true]);
        FundsAccount::create(['name' => FundsAccount::DEPOSIT_NAME, 'tenantId' => $this->tenant->id, 'active' => true, 'isSystem' => true]);
        $this->service = app(MemberLoanService::class);
    }

    private function issue(float $amount, string $loanDate = '2026-01-10', bool $isPublic = true): MemberLoan
    {
        return $this->service->issue($this->tenant->id, [
            'debtorMemberId' => $this->debtor->id,
            'approverMemberId' => $this->approver->id,
            'fundsAccountId' => $this->account->id,
            'amount' => $amount,
            'loanDate' => $loanDate,
            'isPublic' => $isPublic,
        ], $this->user);
    }

    public function test_loan_list_includes_funds_account_name(): void
    {
        $this->issue(100000, '2026-02-03', true);

        $loans = app(MemberLoanRepository::class)->listForTenant($this->tenant->id);

        $first = $loans->first();
        $this->assertSame('Kas', $first->toArray()['fundsAccount']['name'] ?? null);
    }

    public function test_public_report_lists_loan_repayments_without_failing(): void
    {
        $loan = $this->issue(100000, '2026-02-03', true);
        $this->service->repay($this->tenant->id, $loan->id, ['amount' => 40000, 'date' => '2026-02-05'], $this->user);

        $response = $this->getJson('/api/public/reports/t1?month=2&year=2026');

        $response->assertOk();
        $response->assertJsonFragment(['fundsAccountName' => 'Pembayaran Kasbon']);
        $response->assertJsonFragment(['fundsAccountName' => 'Kasbon Anggota/Rekanan']);
    }

    public function test_repayment_cannot_exceed_remaining_balance(): void
    {
        $loan = $this->issue(100000);
        $this->service->repay($this->tenant->id, $loan->id, ['amount' => 60000, 'date' => '2026-02-01'], $this->user);

        $this->expectException(ValidationException::class);
        $this->service->repay($this->tenant->id, $loan->id, ['amount' => 50000, 'date' => '2026-02-02'], $this->user);
    }

    public function test_rejected_repayment_creates_no_rows(): void
    {
        $loan = $this->issue(100000);

        try {
            $this->service->repay($this->tenant->id, $loan->id, ['amount' => 150000, 'date' => '2026-02-01'], $this->user);
        } catch (ValidationException) {
        }

        $this->assertSame(0, Payment::where('loanId', $loan->id)->count());
    }

    public function test_repayment_reduces_outstanding_and_deleting_it_restores_it(): void
    {
        $loan = $this->issue(100000);
        $payment = $this->service->repay($this->tenant->id, $loan->id, ['amount' => 40000, 'date' => '2026-02-01'], $this->user);

        $this->assertSame(PaymentCode::DEBT_REPAYMENT, (int) $payment->code);
        $repo = app(MemberLoanRepository::class);
        $this->assertSame(60000.0, $repo->outstandingPrincipalUntil($this->tenant->id, '2026-12-31', true));

        $this->service->deleteRepayment($this->tenant->id, $payment->id);

        $this->assertSame(100000.0, $repo->outstandingPrincipalUntil($this->tenant->id, '2026-12-31', true));
    }

    public function test_outstanding_is_scoped_to_the_selected_period_end(): void
    {
        $loan = $this->issue(100000, '2026-03-05');
        $this->service->repay($this->tenant->id, $loan->id, ['amount' => 30000, 'date' => '2026-06-01'], $this->user);

        $repo = app(MemberLoanRepository::class);
        $this->assertSame(0.0, $repo->outstandingPrincipalUntil($this->tenant->id, '2026-02-28', true));
        $this->assertSame(100000.0, $repo->outstandingPrincipalUntil($this->tenant->id, '2026-05-31', true));
        $this->assertSame(70000.0, $repo->outstandingPrincipalUntil($this->tenant->id, '2026-06-30', true));
    }

    public function test_private_loans_are_excluded_from_public_outstanding(): void
    {
        $this->issue(100000, '2026-01-10', false);

        $this->assertSame(0.0, app(MemberLoanRepository::class)->outstandingPrincipalUntil($this->tenant->id, '2026-12-31', true));
        $this->assertSame(100000.0, app(MemberLoanRepository::class)->outstandingPrincipalUntil($this->tenant->id, '2026-12-31', false));
    }

    public function test_loan_with_repayments_cannot_be_deleted(): void
    {
        $loan = $this->issue(100000);
        $this->service->repay($this->tenant->id, $loan->id, ['amount' => 10000, 'date' => '2026-02-01'], $this->user);

        try {
            $this->service->delete($this->tenant->id, $loan->id);
            $this->fail('Loan with repayments should not be deletable.');
        } catch (ValidationException) {
        }

        $this->assertNotNull(MemberLoan::find($loan->id));
    }

    public function test_loan_without_repayments_is_hard_deleted(): void
    {
        $loan = $this->issue(100000);

        $this->service->delete($this->tenant->id, $loan->id);

        $this->assertNull(MemberLoan::find($loan->id));
        $this->assertSame(0.0, app(MemberLoanRepository::class)->outstandingPrincipalUntil($this->tenant->id, '2026-12-31', false));
    }

    public function test_debtor_mismatch_is_rejected(): void
    {
        $loan = $this->issue(100000);
        $other = Member::create(['name' => 'Cici', 'houseNumber' => 'B1', 'tenantId' => $this->tenant->id, 'status' => 'active']);

        $this->expectException(ValidationException::class);
        $this->service->repay($this->tenant->id, $loan->id, ['memberId' => $other->id, 'amount' => 1000, 'date' => '2026-02-01'], $this->user);
    }
}
