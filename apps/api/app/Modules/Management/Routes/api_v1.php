<?php

declare(strict_types=1);

use App\Modules\Management\Http\Controllers\Admin\AffiliateController;
use App\Modules\Management\Http\Controllers\Admin\ApprovalController;
use App\Modules\Management\Http\Controllers\Admin\CrmController;
use App\Modules\Management\Http\Controllers\Admin\DashboardController;
use App\Modules\Management\Http\Controllers\Admin\ProvisioningQueueController;
use App\Modules\Management\Http\Controllers\Admin\QuotationController;
use App\Modules\Management\Http\Controllers\Admin\ResellerController;
use App\Modules\Management\Http\Controllers\Admin\ResourceController;
use App\Modules\Management\Http\Controllers\Admin\SecurityCenterController;
use App\Modules\Management\Http\Controllers\Admin\SettingsController;
use App\Modules\Management\Http\Controllers\PortalQuotationController;
use Illuminate\Support\Facades\Route;

// Customer: quotations sent to the organisation. Reading needs billing.view, replying needs billing.manage.
Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('organizations/{organization}/quotations')->as('portal.quotations.')->group(function () {
    Route::get('/', [PortalQuotationController::class, 'index'])->name('index');
    Route::get('{quotation}', [PortalQuotationController::class, 'show'])->name('show');
    Route::post('{quotation}/respond', [PortalQuotationController::class, 'respond'])->middleware('throttle:20,1')->name('respond');
});

$staff = ['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'];

Route::prefix('staff/mgmt')->as('staff.mgmt.')->middleware($staff)->group(function () {
    // Dashboard and reports
    Route::get('dashboard', [DashboardController::class, 'dashboard'])->middleware('permission:analytics.view')->name('dashboard');
    Route::get('reports', [DashboardController::class, 'reports'])->name('reports');                 // lists only the reports the caller may see
    Route::get('reports/{report}', [DashboardController::class, 'report'])->name('report');          // permission checked per report

    // Settings and approval policies
    Route::middleware('permission:system.settings')->group(function () {
        Route::get('settings', [SettingsController::class, 'index'])->name('settings');
        Route::put('settings/{group}', [SettingsController::class, 'update'])->name('settings.update');
        Route::get('approval-policies', [SettingsController::class, 'policies'])->name('policies');
        Route::put('approval-policies/{action}', [SettingsController::class, 'savePolicy'])->where('action', '[a-z._]+')->name('policies.save');
    });

    // Approval workflow
    Route::middleware('permission:approvals.view')->group(function () {
        Route::get('approvals', [ApprovalController::class, 'index'])->name('approvals');
        Route::post('approvals', [ApprovalController::class, 'store'])->middleware('throttle:30,1')->name('approvals.store');
        Route::post('approvals/{approval}/decide', [ApprovalController::class, 'decide'])->middleware('throttle:30,1')->name('approvals.decide');
        Route::post('approvals/{approval}/cancel', [ApprovalController::class, 'cancel'])->name('approvals.cancel');
    });

    // Customer CRM, enterprise accounts and the multi-company hierarchy
    Route::middleware('permission:customers.view')->group(function () {
        Route::get('customers', [CrmController::class, 'index'])->name('customers');
        Route::get('customers/{organization}', [CrmController::class, 'show'])->name('customers.show');
        Route::get('enterprise', [CrmController::class, 'enterprises'])->name('enterprise');
    });
    Route::middleware('permission:customers.manage')->group(function () {
        Route::patch('customers/{organization}', [CrmController::class, 'update'])->name('customers.update');
        Route::post('customers/{organization}/notes', [CrmController::class, 'addNote'])->name('customers.notes');
        Route::put('customers/{organization}/enterprise', [CrmController::class, 'saveEnterprise'])->name('customers.enterprise');
        Route::delete('customers/{organization}/enterprise', [CrmController::class, 'removeEnterprise'])->name('customers.enterprise.remove');
    });

    // Custom quotations
    Route::middleware('permission:quotes.manage')->group(function () {
        Route::get('quotations', [QuotationController::class, 'index'])->name('quotations');
        Route::post('quotations', [QuotationController::class, 'store'])->name('quotations.store');
        Route::get('quotations/{quotation}', [QuotationController::class, 'show'])->name('quotations.show');
        Route::put('quotations/{quotation}', [QuotationController::class, 'update'])->name('quotations.update');
        Route::post('quotations/{quotation}/submit', [QuotationController::class, 'submit'])->name('quotations.submit');
        Route::post('quotations/{quotation}/cancel', [QuotationController::class, 'cancel'])->name('quotations.cancel');
        Route::post('quotations/{quotation}/invoice', [QuotationController::class, 'invoice'])->middleware('permission:billing.manage')->name('quotations.invoice');
    });

    // Resellers
    Route::middleware('permission:resellers.manage')->group(function () {
        Route::get('resellers', [ResellerController::class, 'index'])->name('resellers');
        Route::post('resellers', [ResellerController::class, 'store'])->name('resellers.store');
        Route::get('resellers/{reseller}', [ResellerController::class, 'show'])->name('resellers.show');
        Route::put('resellers/{reseller}', [ResellerController::class, 'update'])->name('resellers.update');
        Route::post('resellers/{reseller}/customers', [ResellerController::class, 'attach'])->name('resellers.attach');
        Route::delete('resellers/{reseller}/customers/{organization}', [ResellerController::class, 'detach'])->name('resellers.detach');
        Route::post('resellers/{reseller}/apply-discount', [ResellerController::class, 'applyDiscount'])->name('resellers.apply');
    });

    // Affiliate finance
    Route::middleware('permission:affiliates.manage')->prefix('affiliate-finance')->group(function () {
        Route::get('overview', [AffiliateController::class, 'overview'])->name('affiliates.overview');
        Route::get('commissions', [AffiliateController::class, 'commissions'])->name('affiliates.commissions');
        Route::post('commissions/{commission}/decide', [AffiliateController::class, 'decide'])->name('affiliates.decide');
        Route::post('accrue', [AffiliateController::class, 'accrue'])->middleware('throttle:6,1')->name('affiliates.accrue');
        Route::get('payouts', [AffiliateController::class, 'payouts'])->name('affiliates.payouts');
        Route::post('payouts', [AffiliateController::class, 'createPayout'])->name('affiliates.payouts.create');
        Route::post('payouts/{payout}/{action}', [AffiliateController::class, 'payoutAction'])->whereIn('action', ['paid', 'reject'])->name('affiliates.payouts.action');
    });

    // Security center
    Route::middleware('permission:security.view')->group(function () {
        Route::get('security/summary', [SecurityCenterController::class, 'summary'])->name('security.summary');
        Route::get('security/login-attempts', [SecurityCenterController::class, 'loginAttempts'])->name('security.logins');
    });

    // Manual provisioning queue
    Route::get('provisioning-queue', [ProvisioningQueueController::class, 'index'])->middleware('permission:services.view')->name('provisioning');

    // Generic record screens (campaigns, leads, pages, posts, redirects, feature flags, affiliates, abuse reports); permissions come from the definition.
    Route::get('resources/{resource}', [ResourceController::class, 'index'])->name('resources.index');
    Route::post('resources/{resource}', [ResourceController::class, 'store'])->name('resources.store');
    Route::get('resources/{resource}/{id}', [ResourceController::class, 'show'])->name('resources.show');
    Route::put('resources/{resource}/{id}', [ResourceController::class, 'update'])->name('resources.update');
    Route::delete('resources/{resource}/{id}', [ResourceController::class, 'destroy'])->name('resources.destroy');
});
