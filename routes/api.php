<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\ExpenseDebtController;
use App\Http\Controllers\Api\CollectionTargetController;
use App\Http\Controllers\Api\FundsAccountController;
use App\Http\Controllers\Api\FundsTransferController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\IuranController;
use App\Http\Controllers\Api\JobMonitorController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\MemberLoanController;
use App\Http\Controllers\Api\PartnerController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PublicReportController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\TenantController;
use App\Http\Controllers\Api\TypeController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WhitelistedController;
use Illuminate\Support\Facades\Route;

Route::prefix('public/reports/{tenantSlug}')->group(function (): void {
    Route::get('/', [PublicReportController::class, 'show']);
    Route::get('summary-pdf', [PublicReportController::class, 'summaryPdf']);
    Route::post('member-iuran', [PublicReportController::class, 'memberIuran']);
    Route::get('kpi', [PublicReportController::class, 'kpi']);
    Route::put('member-pin', [PublicReportController::class, 'updateMemberPin']);
});

Route::prefix('auth')->group(function (): void {
    Route::post('login', [AuthController::class, 'login']);
    Route::middleware('api.auth')->group(function (): void {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::put('password', [AuthController::class, 'updatePassword']);
    });
});

Route::middleware('api.auth')->group(function (): void {
    Route::get('tenants', [TenantController::class, 'index']);
    Route::post('tenants', [TenantController::class, 'store']);

    Route::get('groups', [GroupController::class, 'index']);
    Route::post('groups', [GroupController::class, 'store']);
    Route::delete('groups/{group}', [GroupController::class, 'destroy']);
    Route::get('groups/monthly-payments', [GroupController::class, 'getMonthlyPayments']);

    Route::get('members', [MemberController::class, 'index']);
    Route::post('members', [MemberController::class, 'store']);
    Route::put('members/{member}', [MemberController::class, 'update']);
    Route::post('members/{member}/vacant', [MemberController::class, 'toggleVacant']);
    Route::delete('members/{member}', [MemberController::class, 'destroy']);

    Route::post('whitelisted-member/delete', [WhitelistedController::class, 'destroy']);
    Route::post('whitelisted-member/update', [WhitelistedController::class, 'update']);
    Route::get('whitelisted-member', [WhitelistedController::class, 'index']);
    Route::post('whitelisted-member', [WhitelistedController::class, 'store']);

    Route::get('member-loans', [MemberLoanController::class, 'index']);
    Route::post('member-loans', [MemberLoanController::class, 'store']);
    Route::get('member-loans/outstanding/{memberId}', [MemberLoanController::class, 'outstanding']);
    Route::post('member-loans/{loanId}/update', [MemberLoanController::class, 'update']);
    Route::post('member-loans/{loanId}/repayments', [MemberLoanController::class, 'repay']);
    Route::post('member-loans/{loanId}/delete', [MemberLoanController::class, 'destroy']);

    Route::get('iuran', [IuranController::class, 'index']);

    Route::get('payments', [PaymentController::class, 'index']);
    Route::get('single-payments/form-data', [PaymentController::class, 'getFormData']);
    Route::get('payments/{paymentId}/edit-payor-form-data', [PaymentController::class, 'getEditPayorFormData']);
    Route::post('payments', [PaymentController::class, 'store']);
    Route::post('single-payments', [PaymentController::class, 'storeSinglePayment']);
    Route::put('payments/{payment}/payor', [PaymentController::class, 'updatePaymentPayor']);
    Route::delete('payments/{payment}', [PaymentController::class, 'destroy']);

    Route::get('expenses', [ExpenseController::class, 'index']);
    Route::post('expenses', [ExpenseController::class, 'store']);
    Route::put('expenses/{expense}', [ExpenseController::class, 'update']);
    Route::delete('expenses/{expense}', [ExpenseController::class, 'destroy']);

    Route::get('partners', [PartnerController::class, 'index']);
    Route::post('partners', [PartnerController::class, 'store']);
    Route::put('partners/{partnerId}', [PartnerController::class, 'update']);
    Route::delete('partners/{partnerId}', [PartnerController::class, 'destroy']);
    Route::get('expense-debts', [ExpenseDebtController::class, 'index']);
    Route::get('expense-debts/payable', [ExpenseDebtController::class, 'payable']);
    Route::post('expense-debts', [ExpenseDebtController::class, 'store']);
    Route::put('expense-debts/{debtId}', [ExpenseDebtController::class, 'update']);
    Route::delete('expense-debts/{debtId}', [ExpenseDebtController::class, 'destroy']);

    Route::get('users', [UserController::class, 'index']);
    Route::post('users', [UserController::class, 'store']);
    Route::put('users/{user}', [UserController::class, 'update']);
    Route::put('users/{user}/role', [UserController::class, 'updateRole']);
    Route::delete('users/{user}', [UserController::class, 'destroy']);

    Route::get('funds-accounts', [FundsAccountController::class, 'index']);
    Route::post('funds-accounts', [FundsAccountController::class, 'store']);
    Route::put('funds-accounts/{fundsAccount}', [FundsAccountController::class, 'update']);
    Route::delete('funds-accounts/{fundsAccount}', [FundsAccountController::class, 'destroy']);

    Route::get('collection-targets', [CollectionTargetController::class, 'index']);
    Route::post('collection-targets', [CollectionTargetController::class, 'store']);
    Route::put('collection-targets/financial-period', [CollectionTargetController::class, 'updateFinancialPeriod']);
    Route::put('collection-targets/{collectionTarget}', [CollectionTargetController::class, 'update']);
    Route::delete('collection-targets/{collectionTarget}', [CollectionTargetController::class, 'destroy']);

    Route::get('funds-transfers', [FundsTransferController::class, 'index']);
    Route::post('funds-transfers', [FundsTransferController::class, 'store']);
    Route::delete('funds-transfers/{fundsTransfer}', [FundsTransferController::class, 'destroy']);

    Route::get('types', [TypeController::class, 'index']);
    Route::post('types', [TypeController::class, 'store']);
    Route::put('types/{type}', [TypeController::class, 'update']);
    Route::delete('types/{type}', [TypeController::class, 'destroy']);

    Route::get('settings', [SettingController::class, 'index']);
    Route::get('settings/{fieldId}', [SettingController::class, 'show']);
    Route::post('settings/upsert', [SettingController::class, 'upsert']);

    Route::get('balances', [ReportController::class, 'getBalances']);
    Route::get('report/kpi', [ReportController::class, 'getKPI']);
    Route::prefix('dashboard')->group(function (): void {
        Route::get('financial-overview', [DashboardController::class, 'financialOverview']);
        Route::get('current-period-overview', [DashboardController::class, 'currentPeriodOverview']);
        Route::get('historical-performance', [DashboardController::class, 'historicalPerformance']);
        Route::get('fund-account-details', [DashboardController::class, 'fundAccountDetails']);
    });
    Route::get('report/overdue', [ReportController::class, 'getOverdue']);
    Route::get('report/payment-settled', [ReportController::class, 'getPaymentSettled']);

    Route::prefix('admin/jobs')->group(function (): void {
        Route::get('/', [JobMonitorController::class, 'overview']);
        Route::get('runs', [JobMonitorController::class, 'runs']);
        Route::post('run', [JobMonitorController::class, 'run']);
    });
});
