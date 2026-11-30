<?php

namespace Tests\Feature;

use App\Models\CollectionTarget;
use App\Models\Expense;
use App\Models\ExpenseDebt;
use App\Models\ExpenseSourceOfFunds;
use App\Models\FundsAccount;
use App\Models\FundsAccountMonthlyTarget;
use App\Models\FundsTransfer;
use App\Models\Group;
use App\Http\Middleware\ApiTokenAuth;
use App\Models\Member;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\PaymentAux;
use App\Models\PaymentBreakdown;
use App\Models\PaymentMember;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\Type;
use App\Models\User;
use App\Models\Whitelisted;
use App\Repositories\PaymentRepository;
use App\Services\DashboardService;
use App\Services\FundsAccountBalanceCalculator;
use App\Services\MemberLoanService;
use App\Support\Constants;
use App\Support\PaymentCode;
use App\Support\TypeCode;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DashboardServiceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private Group $group;
    private FundsAccount $kas;
    private FundsAccount $privateKas;
    private FundsAccount $deposit;
    private DashboardService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-05-15 10:00:00');

        $this->tenant = Tenant::create(['name' => 'T1', 'slug' => 't1']);
        $this->user = User::create(['username' => 'u1', 'password' => 'x', 'tenantId' => $this->tenant->id]);
        $this->group = Group::create(['name' => 'RT1', 'tenantId' => $this->tenant->id]);
        $this->kas = FundsAccount::create(['name' => 'Kas', 'tenantId' => $this->tenant->id, 'active' => true]);
        $this->privateKas = FundsAccount::create(['name' => 'Kas RT1', 'tenantId' => $this->tenant->id, 'active' => true, 'groupId' => $this->group->id]);
        $this->deposit = FundsAccount::create(['name' => FundsAccount::DEPOSIT_NAME, 'tenantId' => $this->tenant->id, 'active' => true, 'isSystem' => true]);
        $this->setStart('2026-01-01');
        CollectionTarget::create([
            'tenantId' => $this->tenant->id,
            'effectiveDate' => CollectionTarget::BASELINE_DATE,
            'target' => 80,
        ]);
        $this->service = app(DashboardService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setStart(string $date): void
    {
        Setting::updateOrCreate(
            ['tenantId' => $this->tenant->id, 'fieldId' => Constants::SETTING_PAYMENT_COLLECTION_STARTDATE],
            ['dateValue' => $date]
        );
    }

    private function member(string $name, bool $inGroup = true, string $status = 'active'): Member
    {
        return Member::create([
            'name' => $name, 'houseNumber' => $name, 'tenantId' => $this->tenant->id,
            'status' => $status, 'groupId' => $inGroup ? $this->group->id : null,
        ]);
    }

    private function payment(Member $member, array $breakdowns, array $attrs = [], ?array $period = null): Payment
    {
        $payment = Payment::create(array_merge([
            'memberId' => $member->id, 'tenantId' => $this->tenant->id, 'treasurerId' => $this->user->id,
            'amount' => array_sum(array_column($breakdowns, 'amount')),
            'date' => '2026-03-05', 'status' => 'paid', 'code' => PaymentCode::MONTHLY_PAYMENT,
        ], $attrs));
        foreach ($breakdowns as $b) {
            PaymentBreakdown::create(['paymentId' => $payment->id, 'amount' => $b['amount'], 'fundsAccountId' => $b['account']->id]);
        }
        if ($period) {
            PaymentAux::create([
                'tenantId' => $this->tenant->id, 'paymentId' => $payment->id, 'groupId' => $this->group->id,
                'year' => $period[0], 'month' => $period[1], 'totalMember' => 1, 'amountPerMember' => $payment->amount, 'incentiveAmount' => 0,
            ]);
            PaymentMember::create([
                'tenantId' => $this->tenant->id, 'memberId' => $member->id, 'paymentId' => $payment->id,
                'year' => $period[0], 'month' => $period[1], 'amount' => $payment->amount,
                'paymentBreakdown' => array_map(fn ($b) => ['amount' => $b['amount'], 'fundsAccountId' => $b['account']->id], $breakdowns),
            ]);
        }

        return $payment;
    }

    private function expense(float $amount, FundsAccount $account, ?string $status, string $date = '2026-03-10'): Expense
    {
        $expense = Expense::create([
            'title' => 'x', 'amount' => $amount, 'date' => $date, 'status' => $status, 'tenantId' => $this->tenant->id, 'treasurerId' => $this->user->id,
        ]);
        ExpenseSourceOfFunds::create(['expenseId' => $expense->id, 'amount' => $amount, 'fundsAccountId' => $account->id]);

        return $expense;
    }

    private function target(FundsAccount $account, float $amount, string $effective): void
    {
        FundsAccountMonthlyTarget::create(['fundsAccountId' => $account->id, 'amount' => $amount, 'effectiveDate' => $effective]);
    }

    private function vacantType(): Type
    {
        return Type::create([
            'tenantId' => $this->tenant->id, 'group' => 'whitelist', 'type' => 'Vacant',
            'isSystem' => true, 'code' => TypeCode::MEMBER_VACANT, 'active' => true,
        ]);
    }

    private function otherType(): Type
    {
        return Type::create(['tenantId' => $this->tenant->id, 'group' => 'whitelist', 'type' => 'Sosial', 'isSystem' => false, 'active' => true]);
    }

    private function balance(FundsAccount $account): float
    {
        return app(FundsAccountBalanceCalculator::class)->balances($this->tenant->id)[$account->id]['balance'];
    }

    public function test_balance_combines_payments_expenses_and_transfers(): void
    {
        $member = $this->member('A1');
        $this->payment($member, [['account' => $this->kas, 'amount' => 1000]], [], [2026, 3]);
        $this->expense(300, $this->kas, 'paid');
        $this->expense(999, $this->kas, 'pending');
        $this->expense(111, $this->kas, 'unpaid');
        $this->expense(50, $this->kas, null);
        FundsTransfer::create([
            'tenantId' => $this->tenant->id, 'fromFundsAccountId' => $this->kas->id,
            'toFundsAccountId' => $this->privateKas->id, 'amount' => 200, 'date' => '2026-03-20', 'month' => 3, 'year' => 2026,
        ]);

        $this->assertEquals(450.0, $this->balance($this->kas));
        $this->assertEquals(200.0, $this->balance($this->privateKas));

        $overview = $this->service->financialOverview($this->tenant->id);
        $this->assertEquals(450.0, $overview['publicBalance']);
        $this->assertEquals(200.0, $overview['privateBalance']);
        $this->assertEquals(0.0, $overview['depositBalance']);
        $this->assertEquals(650.0, $overview['totalBalance']);
        $this->assertEquals(1110.0, $overview['pendingExpenses']);
    }

    public function test_partially_repaid_loan_deducts_only_outstanding_and_ignores_is_public(): void
    {
        $debtor = $this->member('A1');
        $approver = $this->member('A2');
        $this->payment($debtor, [['account' => $this->kas, 'amount' => 1000]], [], [2026, 3]);

        $loans = app(MemberLoanService::class);
        $loan = $loans->issue($this->tenant->id, [
            'debtorMemberId' => $debtor->id, 'approverMemberId' => $approver->id, 'fundsAccountId' => $this->kas->id,
            'amount' => 400, 'loanDate' => '2026-03-10', 'isPublic' => false,
        ], $this->user);
        $loans->repay($this->tenant->id, $loan->id, ['amount' => 100, 'date' => '2026-03-12'], $this->user);

        // 1000 income - 300 outstanding; the 100 repayment must not be added on top.
        $this->assertEquals(700.0, $this->balance($this->kas));
        $overview = $this->service->financialOverview($this->tenant->id);
        $this->assertEquals(300.0, $overview['memberLoanOutstanding']);
        $this->assertEquals(700.0, $overview['totalBalance'] - $overview['depositBalance'] - $overview['privateBalance']);
    }

    public function test_future_period_payments_are_deposit_and_totals_reconcile(): void
    {
        $member = $this->member('A1');
        $this->payment($member, [['account' => $this->kas, 'amount' => 500]], ['date' => '2026-05-01'], [2026, 8]);

        $overview = $this->service->financialOverview($this->tenant->id);
        $this->assertEquals(0.0, $overview['publicBalance']);
        $this->assertEquals(500.0, $overview['depositBalance']);

        $details = $this->service->fundAccountDetails($this->tenant->id);
        $this->assertEquals($overview['publicBalance'], collect($details['publicAccounts'])->sum('balance'));
        $this->assertEquals($overview['privateBalance'], collect($details['privateAccounts'])->sum('balance'));
        $this->assertSame(['Kas'], array_column($details['publicAccounts'], 'name'));
    }

    public function test_records_before_collection_start_date_are_ignored(): void
    {
        $member = $this->member('A1');
        $this->payment($member, [['account' => $this->kas, 'amount' => 900]], ['date' => '2025-12-31'], [2025, 12]);

        $this->assertEquals(0.0, $this->balance($this->kas) * 0 + $this->service->financialOverview($this->tenant->id)['totalBalance']);
    }

    public function test_expense_debt_outstanding_uses_remaining_amount(): void
    {
        $partner = Partner::create(['tenantId' => $this->tenant->id, 'name' => 'Toko', 'status' => 'active']);
        $debt = ExpenseDebt::create([
            'tenantId' => $this->tenant->id, 'partnerId' => $partner->id, 'memberId' => $this->member('D1')->id, 'name' => 'Toko', 'amount' => 1000, 'date' => '2026-03-01',
            'createdBy' => $this->user->id,
        ]);
        $paid = $this->expense(400, $this->kas, 'paid');
        $paid->update(['expenseDebtId' => $debt->id]);

        $overview = $this->service->financialOverview($this->tenant->id);
        $this->assertEquals(600.0, $overview['expenseDebtOutstanding']);
    }

    public function test_updated_at_considers_all_entities_and_handles_empty(): void
    {
        $this->assertNull($this->service->financialOverview($this->tenant->id)['updatedAt']);

        $member = $this->member('A1');
        $this->payment($member, [['account' => $this->kas, 'amount' => 10]], ['date' => '2026-03-05']);
        $this->expense(1, $this->kas, 'paid', '2026-04-01');

        $updated = $this->service->financialOverview($this->tenant->id)['updatedAt'];
        $this->assertNotNull($updated);
        $this->assertSame('2026-04-01', Carbon::parse($updated)->toDateString());

        FundsTransfer::create([
            'tenantId' => $this->tenant->id, 'fromFundsAccountId' => $this->kas->id,
            'toFundsAccountId' => $this->privateKas->id, 'amount' => 1, 'date' => '2026-02-01', 'month' => 2, 'year' => 2026,
        ]);
        $updated = $this->service->financialOverview($this->tenant->id)['updatedAt'];
        $this->assertSame('2026-05-15', Carbon::parse($updated)->toDateString());
    }

    public function test_current_period_overview_uses_kpi_and_public_income_only(): void
    {
        $mock = Mockery::mock(PaymentRepository::class);
        $mock->shouldReceive('getKPI')->once()->with($this->tenant->id, 2026, 5)->andReturn([
            (object) ['numberOfMember' => 10, 'numberOfWaitlisted' => 2, 'target' => 6],
        ]);
        $this->app->instance(PaymentRepository::class, $mock);

        $this->target($this->kas, 100, '2026-01-01');
        $this->target($this->kas, 150.55, '2026-05-01');
        $this->target($this->kas, 999, '2026-06-01');

        $member = $this->member('A1');
        $this->payment($member, [
            ['account' => $this->kas, 'amount' => 200],
            ['account' => $this->privateKas, 'amount' => 50],
        ], ['date' => '2026-05-02'], [2026, 5]);
        $this->payment($member, [['account' => $this->kas, 'amount' => 70]], ['date' => '2026-05-03', 'code' => PaymentCode::DONATION], [2026, 5]);
        $this->payment($member, [['account' => $this->kas, 'amount' => 80]], ['date' => '2026-05-03', 'status' => 'pending'], [2026, 5]);
        $this->expense(30, $this->kas, 'paid', '2026-05-04');
        $this->expense(40, $this->kas, 'pending', '2026-05-04');

        $result = app(DashboardService::class)->currentPeriodOverview($this->tenant->id);

        $this->assertSame(10, $result['totalMembers']);
        $this->assertSame(2, $result['whitelistedMembers']);
        $this->assertSame(6, $result['targetMembers']);
        $this->assertEquals(903.3, $result['targetIncome']);
        $this->assertEquals(200.0, $result['income']);
        $this->assertEquals(30.0, $result['expense']);
        $this->assertEquals(703.3, $result['remainingTarget']);
        $this->assertEquals(22.14, $result['achievementPercentage']);
    }

    public function test_current_period_handles_zero_target(): void
    {
        $mock = Mockery::mock(PaymentRepository::class);
        $mock->shouldReceive('getKPI')->andReturn([]);
        $this->app->instance(PaymentRepository::class, $mock);

        $result = app(DashboardService::class)->currentPeriodOverview($this->tenant->id);

        $this->assertSame(0, $result['totalMembers']);
        $this->assertEquals(0.0, $result['targetIncome']);
        $this->assertEquals(0.0, $result['achievementPercentage']);
    }

    public function test_historical_excludes_current_period_and_uses_eligibility_and_partial_payments(): void
    {
        // Periods Jan..Apr 2026 (May is current). Target 100 per member, 5 members.
        $this->target($this->kas, 100, '2026-01-01');
        $members = collect(range(1, 5))->map(fn ($i) => $this->member("M$i"));
        $vacantType = $this->vacantType();
        $socialType = $this->otherType();

        // M5 vacant until 2026-02-28 (joins in March); M4 whitelisted for all of April.
        Whitelisted::create(['tenantId' => $this->tenant->id, 'memberId' => $members[4]->id, 'typeId' => $vacantType->id, 'dateFrom' => '2025-06-01', 'dateTo' => '2026-02-28']);
        Whitelisted::create(['tenantId' => $this->tenant->id, 'memberId' => $members[3]->id, 'typeId' => $socialType->id, 'dateFrom' => '2026-04-01', 'dateTo' => '2026-04-30']);

        // M1 pays fully every period, M2 pays partially (60) in Jan, M3 pays nothing; plus a current-period payment.
        foreach ([1, 2, 3, 4] as $m) {
            $this->payment($members[0], [['account' => $this->kas, 'amount' => 100], ['account' => $this->privateKas, 'amount' => 25]], [], [2026, $m]);
        }
        $this->payment($members[1], [['account' => $this->kas, 'amount' => 60]], [], [2026, 1]);
        $this->payment($members[0], [['account' => $this->kas, 'amount' => 999]], ['date' => '2026-05-02'], [2026, 5]);

        $result = $this->service->historicalPerformance($this->tenant->id);

        // Eligible (non-vacant, non-whitelisted) members per period: Jan 4, Feb 4, Mar 5, Apr 4.
        // Target counts = floor(n*0.8): 3, 3, 4, 3 => targets 300+300+400+300 = 1300; collected 400 + 60.
        $this->assertSame(4, $result['periodCount']);
        $this->assertEquals(1300.0, $result['targetIncome']);
        $this->assertEquals(460.0, $result['collectedIncome']);
        $this->assertEquals(840.0, $result['uncollectedIncome']);
        $this->assertEquals(35.38, $result['collectionPercentage']);
        // Failed member-periods: M2 (Jan partial, Feb, Mar, Apr)=4, M3 4 periods=4, M4 Jan-Mar=3, M5 Mar-Apr=2 (not Jan/Feb).
        $this->assertSame(13, $result['failedPayments']);
    }

    public function test_historical_is_empty_without_completed_periods_or_target(): void
    {
        $this->setStart('2026-05-01');
        $result = $this->service->historicalPerformance($this->tenant->id);
        $this->assertSame(0, $result['periodCount']);
        $this->assertEquals(0.0, $result['collectionPercentage']);

        $this->setStart('2026-01-01');
        $this->member('M1');
        $result = $this->service->historicalPerformance($this->tenant->id);
        $this->assertEquals(100.0, $result['collectionPercentage']);
        $this->assertSame(0, $result['failedPayments']);
    }

    public function test_endpoints_are_independent_and_return_only_their_section(): void
    {
        $this->user->forceFill(['role' => 'tenant_admin'])->save();
        $this->withoutMiddleware(ApiTokenAuth::class)->actingAs($this->user);

        $this->getJson('/api/dashboard/financial-overview')
            ->assertOk()->assertJsonStructure(['updatedAt', 'publicBalance', 'privateBalance', 'depositBalance', 'totalBalance', 'memberLoanOutstanding', 'pendingExpenses', 'expenseDebtOutstanding'])
            ->assertJsonMissing(['income']);
        $this->getJson('/api/dashboard/fund-account-details')
            ->assertOk()->assertJsonStructure(['publicAccounts', 'privateAccounts']);
        $this->getJson('/api/dashboard/historical-performance')
            ->assertOk()->assertJsonStructure(['uncollectedIncome', 'failedPayments', 'collectionPercentage']);
    }
}
