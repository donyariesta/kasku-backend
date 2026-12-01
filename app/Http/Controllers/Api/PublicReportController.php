<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\ExpenseRepository;
use App\Repositories\MemberLoanRepository;
use App\Repositories\FundsAccountRepository;
use App\Repositories\PaymentRepository;
use App\Repositories\SettingRepository;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\PaymentBreakdown;
use App\Models\PaymentMember;
use App\Services\ExpenseDebtReportService;
use App\Support\PaymentCode;
use App\Support\Constants;
use App\Support\GoogleTagId;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class PublicReportController extends Controller
{
    public function __construct(private ExpenseDebtReportService $debtReport)
    {
    }

    public function show(Request $request, string $tenantSlug): JsonResponse
    {
        $payload = $request->validate([
            'month' => 'required|integer|min:1|max:12',
            'year' => 'required|integer|min:2000|max:2100',
        ]);

        $tenant = $this->findTenant($tenantSlug);
        if (!$tenant) {
            return response()->json(['error' => 'Report not found'], 404);
        }

        $settingRepository = new SettingRepository();
        $tenantType = $this->tenantType($tenant, $settingRepository);
        [$month, $year] = $this->reportPeriod($payload, $tenantType);

        return response()->json([
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
            ],
            'settings' => [
                'tenantType' => $tenantType,
                'googleTagId' => GoogleTagId::sanitize(
                    $settingRepository->getSetting($tenant->id, Constants::SETTING_GOOGLE_TAG_ID)
                ),
            ],
            'financialSummary' => $this->financialSummary($tenant->id, $month, $year),
            'transactions' => $this->monthlyTransactions($tenant->id, $month, $year),
        ]);
    }

    public function summaryPdf(Request $request, string $tenantSlug)
    {
        $payload = $request->validate([
            'month' => 'required|integer|min:1|max:12',
            'year' => 'required|integer|min:2000|max:2100',
        ]);

        $tenant = $this->findTenant($tenantSlug);
        if (!$tenant) {
            return response()->json(['error' => 'Report not found'], 404);
        }

        $tenantType = $this->tenantType($tenant, new SettingRepository());
        [$month, $year] = $this->reportPeriod($payload, $tenantType);
        $summary = $this->financialSummary($tenant->id, $month, $year);

        $fileName = $month && $year
            ? sprintf('ringkasan-keuangan-%04d-%02d.pdf', $year, $month)
            : 'ringkasan-keuangan.pdf';

        return Pdf::loadView('reports.financial-summary', [
            'tenant' => $tenant,
            'tenantType' => $tenantType,
            'isEvent' => $tenantType === Constants::TENANT_TYPE_EVENT,
            'summary' => $summary,
            'periodLabel' => $month ? mb_strtoupper(Carbon::create($year, $month, 1)->locale('id')->translatedFormat('F Y')) : null,
            'periodStart' => Carbon::parse($summary['period']['startDate'])->locale('id')->translatedFormat('j F Y'),
            'periodEnd' => Carbon::parse($summary['period']['endDate'])->locale('id')->translatedFormat('j F Y'),
            'printDate' => Carbon::now('Asia/Jakarta')->locale('id')->translatedFormat('j F Y'),
        ])->setPaper('a4')->download($fileName);
    }

    private function tenantType(Tenant $tenant, SettingRepository $settings): string
    {
        return $settings->getSetting($tenant->id, Constants::SETTING_TENANT_TYPE) ?? Constants::TENANT_TYPE_NEIGHBORHOOD;
    }

    /** @return array{0: int|null, 1: int|null} */
    private function reportPeriod(array $payload, string $tenantType): array
    {
        if ($tenantType === Constants::TENANT_TYPE_EVENT) {
            return [null, null];
        }

        return [(int) $payload['month'], (int) $payload['year']];
    }

    public function kpi(Request $request, string $tenantSlug): JsonResponse
    {
        $payload = $request->validate([
            'year' => 'required|integer|min:2000|max:2100',
            'month' => 'nullable|integer|min:0|max:12',
        ]);

        $tenant = $this->findTenant($tenantSlug);
        if (!$tenant) {
            return response()->json(['error' => 'Report not found'], 404);
        }

        $kpi = (new PaymentRepository())->getKPI($tenant->id, $payload['year'], $payload['month'] ?? 0);

        return response()->json($kpi);
    }

    public function memberIuran(Request $request, string $tenantSlug): JsonResponse
    {
        $tenant = $this->findTenant($tenantSlug);
        if (!$tenant) {
            return response()->json(['error' => 'Report not found'], 404);
        }

        $payload = $request->validate([
            'houseNumber' => 'required|string',
            'pin' => 'required|string|min:4|max:32',
            'year' => 'required|integer|min:2000|max:2100',
        ]);

        $member = $this->findMemberByHouseNumber($tenant->id, $payload['houseNumber']);
        if (!$member || !$this->pinMatches($member, $payload['pin'])) {
            return response()->json(['error' => 'Nomor rumah atau PIN tidak sesuai'], 403);
        }

        return response()->json($this->memberIuranPayload($tenant, $member, (int) $payload['year']));
    }

    public function updateMemberPin(Request $request, string $tenantSlug): JsonResponse
    {
        $tenant = $this->findTenant($tenantSlug);
        if (!$tenant) {
            return response()->json(['error' => 'Report not found'], 404);
        }

        $payload = $request->validate([
            'houseNumber' => 'required|string',
            'pin' => 'required|string|min:4|max:32',
            'newPin' => 'required|string|min:4|max:32',
            'year' => 'nullable|integer|min:2000|max:2100',
        ]);

        $member = $this->findMemberByHouseNumber($tenant->id, $payload['houseNumber']);
        if (!$member || !$this->pinMatches($member, $payload['pin'])) {
            return response()->json(['error' => 'Nomor rumah atau PIN tidak sesuai'], 403);
        }

        $member->update(['memberPinHash' => Hash::make($payload['newPin'])]);

        return response()->json([
            'success' => true,
            'report' => $this->memberIuranPayload(
                $tenant,
                $member->refresh(),
                (int) ($payload['year'] ?? now()->year)
            ),
        ]);
    }

    private function findTenant(string $slug): ?Tenant
    {
        return Tenant::query()->where('slug', $slug)->first();
    }

    private function findMemberByHouseNumber(string $tenantId, string $houseNumber): ?Member
    {
        $normalized = $this->normalizeHouseNumber($houseNumber);

        return Member::query()
            ->where('tenantId', $tenantId)
            ->with('group')
            ->get()
            ->first(fn (Member $member) => $this->normalizeHouseNumber($member->houseNumber) === $normalized);
    }

    private function normalizeHouseNumber(string $houseNumber): string
    {
        return strtolower(preg_replace('/\s+/', '', trim($houseNumber)) ?? '');
    }

    private function pinMatches(Member $member, string $pin): bool
    {
        if ($member->memberPinHash) {
            return Hash::check($pin, $member->memberPinHash);
        }

        return hash_equals('123456', $pin);
    }

    private function financialSummary(string $tenantId, $month, $year): array
    {
        $monthStart = Carbon::create(2025, 01, 1, 0, 0, 0, 'Asia/Jakarta')->startOfDay();
        $monthEnd = Carbon::create(now()->year, now()->month, 1, 0, 0, 0, 'Asia/Jakarta')->endOfMonth()->endOfDay();
        $lastMonthEnd = Carbon::create(2025, 01, 1, 0, 0, 0, 'Asia/Jakarta')->subDay()->endOfDay();
        if ($month && $year) {
            $monthStart = Carbon::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta')->startOfDay();
            $lastMonthEnd = Carbon::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta')->subDay()->endOfDay();
            $monthEnd = Carbon::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta')->endOfMonth()->endOfDay();
        }

        $fundsAccountRepository = new FundsAccountRepository();
        $openingBalances = $fundsAccountRepository->getBalanceUntil($tenantId, $lastMonthEnd, null, true);
        $closingBalances = $fundsAccountRepository->getBalanceUntil($tenantId, $monthEnd, null, true);

        $kasbon = $this->kasbonForPeriod($tenantId, $monthStart, $monthEnd);

        $expenseRepository = new ExpenseRepository();
        $monthExpenses = $expenseRepository->getExpensesTypeOnMonth($tenantId, $year, $month);
        $expenseRows = collect($monthExpenses)->all();
        if ($kasbon['visible']) {
            $expenseRows[] = ['type' => 'Kasbon Anggota/Rekanan', 'amount' => $kasbon['disbursed']];
        }
        $totalExpense = round(collect($expenseRows)->sum('amount'), 2);

        $paymentRepository = new PaymentRepository();
        $monthlyIncomePerGroup = $paymentRepository->getMonthlyIncomePerGroup($tenantId, $year, $month);
        $totalDeposit = $monthlyIncomePerGroup->map(fn ($income) => ($income['details']['deposit'] ?? 0))->sum();
        $kasbonRepaid = $kasbon['visible'] ? $kasbon['repaid'] : 0;
        $totalIncome = round(collect($monthlyIncomePerGroup)->sum('amount') - $totalDeposit + $kasbonRepaid, 2);
        if ($kasbonRepaid > 0) {
            $monthlyIncomePerGroup = $monthlyIncomePerGroup->push([
                'groupId' => null,
                'groupName' => 'Pembayaran Kasbon',
                'amount' => $kasbonRepaid,
                'details' => [],
            ]);
        }

        return [
            'period' => [
                'month' => $month,
                'year' => $year,
                'startDate' => $monthStart->toIso8601String(),
                'endDate' => $monthEnd->toIso8601String(),
                'label' => $monthStart->locale('id')->translatedFormat('F Y'),
            ],
            'summary' => [
                'totalIncome' => $totalIncome,
                'totalExpense' => $totalExpense,
                'totalDeposit' => $totalDeposit,
                'totalDepositExpensed' => round(collect($monthlyIncomePerGroup)->filter(fn($expense) => $expense['groupId'] == '000')->sum('amount'), 2),
                'monthlyDifference' => round($totalIncome - $totalExpense, 2),
                'openingBalance' => round(collect($openingBalances)->filter(fn ($account) => !$account['isDeposit'])->sum('balance'), 2),
                'kasbon' => $kasbon['visible'] ? -$kasbon['outstanding'] : null,
                'depositBalanceOpening' => round(collect($openingBalances)->filter(fn ($account) => $account['isDeposit'])->sum('balance'), 2),
                'depositBalance' => round(collect($closingBalances)->filter(fn ($account) => $account['isDeposit'])->sum('balance'), 2),
                'closingBalance' => round(collect($closingBalances)->filter(fn ($account) => !$account['isDeposit'])->sum('balance'), 2),
            ],
            'incomeByGroup' => $monthlyIncomePerGroup->all(),
            'expensesByType' => collect($expenseRows)
                ->sortBy('type')
                ->values()
                ->all(),
            'utangBelanja' => $this->debtReport->summaryUntil($tenantId, $monthEnd),
            'openingBalancesByAccount' => $openingBalances,
            'closingBalancesByAccount' => $closingBalances,
        ];
    }

    private function monthlyTransactions(string $tenantId, $month, $year): array
    {
        $monthStart = Carbon::create(2025, 01, 1, 0, 0, 0, 'Asia/Jakarta')->startOfDay();
        $monthEnd = Carbon::create(now()->year, now()->month, 1, 0, 0, 0, 'Asia/Jakarta')->endOfMonth()->endOfDay();
        if ($month && $year) {
            $monthStart = Carbon::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta')->startOfDay();
            $monthEnd = Carbon::create($year, $month, 1, 0, 0, 0, 'Asia/Jakarta')->endOfMonth()->endOfDay();
        }

        $expenseRepository = new ExpenseRepository();
        $expenses = $expenseRepository->getExpenses(['tenantId' => $tenantId, 'betweenDate' => [$monthStart, $monthEnd]]);

        $paymentRepository = new PaymentRepository();
        $payments = $paymentRepository->getPayments(['tenantId' => $tenantId, 'betweenDate' => [$monthStart, $monthEnd]]);

        $depositRows = $payments->filter(fn($payment) => $payment['fundsAccountName'] == 'Deposit');
        $incomeRows = $payments->filter(fn($payment) => $payment['fundsAccountName'] != 'Deposit');

        $kasbon = $this->kasbonForPeriod($tenantId, $monthStart, $monthEnd);
        $kasbonIncomeRows = $kasbon['visible']
            ? $kasbon['repayments']->map(fn ($payment) => [
                'id' => 'kasbon-repayment-' . $payment->id,
                'date' => Carbon::parse($payment->date)->toDateString(),
                'memberName' => $payment->loan?->debtor?->name,
                'houseNumber' => $payment->loan?->debtor?->houseNumber,
                'groupId' => null,
                'code' => PaymentCode::DEBT_REPAYMENT,
                'amount' => (float) $payment->amount,
                'fundsAccountName' => 'Pembayaran Kasbon',
                'notes' => $payment->notes,
            ])->all()
            : [];
        $kasbonExpenseRows = $kasbon['visible']
            ? $kasbon['disbursements']->map(fn ($loan) => [
                'id' => 'kasbon-' . $loan->id,
                'date' => Carbon::parse($loan->loanDate)->toDateString(),
                'memberName' => $loan->debtor?->name,
                'houseNumber' => $loan->debtor?->houseNumber,
                'amount' => (float) $loan->amount,
                'fundsAccountName' => 'Kasbon Anggota/Rekanan',
                'notes' => $loan->notes,
            ])->all()
            : [];

        return [
            'period' => [
                'month' => $month,
                'year' => $year,
                'label' => $monthStart->locale('id')->translatedFormat('F Y'),
            ],
            'incomeTransactions' => collect($incomeRows)->concat($kasbonIncomeRows)->sortBy('date')->values()->all(),
            'expenseTransactions' => collect($expenses)
                ->map(fn($expense) => [...$expense, 'fundsAccountName' => $expense['sourceOfFundsCompacted']])
                ->concat($kasbonExpenseRows)
                ->sortBy('date')
                ->values()
                ->all(),
            'depositTransactions' => collect($depositRows)->sortBy('date')->values()->all(),
            'expenseDebtTransactions' => $this->debtReport->transactionsBetween($tenantId, $monthStart, $monthEnd),
        ];
    }

    /**
     * Public Kasbon figures for the period. Visible when a public loan is outstanding
     * at the start of the period or was disbursed within it.
     */
    private function kasbonForPeriod(string $tenantId, Carbon $monthStart, Carbon $monthEnd): array
    {
        $loanRepository = new MemberLoanRepository();
        $lastMonthEnd = $monthStart->copy()->subDay()->endOfDay();

        $openingOutstanding = $loanRepository->outstandingPrincipalUntil($tenantId, $lastMonthEnd, true);
        $outstanding = $loanRepository->outstandingPrincipalUntil($tenantId, $monthEnd, true);
        $disbursements = $loanRepository->publicDisbursementsBetween($tenantId, $monthStart, $monthEnd);
        $repayments = $loanRepository->publicRepaymentsBetween($tenantId, $monthStart, $monthEnd);

        return [
            'visible' => $openingOutstanding > 0 || $disbursements->isNotEmpty(),
            'outstanding' => $outstanding,
            'disbursed' => round((float) $disbursements->sum('amount'), 2),
            'repaid' => round((float) $repayments->sum('amount'), 2),
            'disbursements' => $disbursements,
            'repayments' => $repayments,
        ];
    }

    private function memberIuranPayload(Tenant $tenant, Member $member, int $year): array
    {
        $settingRepository = new \App\Repositories\SettingRepository();
        $firstPaymentDate = $settingRepository->getSetting($tenant->id, Constants::SETTING_PAYMENT_COLLECTION_STARTDATE);

        $payments = PaymentMember::query()
            ->where('tenantId', $tenant->id)
            ->where('memberId', $member->id)
            ->where('year', $year)
            ->get();

        $monthlyPaymentsStatus = [];
        for ($month = 1; $month <= 12; $month++) {
            $monthEnd = Carbon::create($year, $month, 1)->endOfMonth()->endOfDay();

            $monthlyPayment = $payments->filter(
                fn (PaymentMember $payment) => (int) $payment->month === $month
            );

             if ($monthlyPayment->isEmpty() && $firstPaymentDate && $monthEnd->lt(Carbon::parse($firstPaymentDate))) {
                $monthlyPaymentsStatus[] = [
                    'month' => $month,
                    'year' => $year,
                    'status' => 'not_due',
                    'paidAmount' => 0,
                ];
                continue;
            }

            $monthlyPaymentsStatus[] = [
                'firstPaymentDate' => $firstPaymentDate,
                'month' => $month,
                'year' => $year,
                'status' => $monthlyPayment->isNotEmpty() ? 'paid' : 'unpaid',
                'paidAmount' => $monthlyPayment->isNotEmpty() ? $monthlyPayment->first()['amount'] : 0,
            ];
        }

        return [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
            ],
            'member' => [
                'id' => $member->id,
                'name' => $member->name,
                'houseNumber' => $member->houseNumber,
                'groupName' => $member->group?->name,
            ],
            'year' => $year,
            'monthlyPaymentsStatus' => $monthlyPaymentsStatus,
        ];
    }
}
