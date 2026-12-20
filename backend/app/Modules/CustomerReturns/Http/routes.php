<?php

use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use App\Modules\CustomerReturns\Http\Controllers\CustomerCreditNoteController as Notes;
use App\Modules\CustomerReturns\Http\Controllers\CustomerReturnController as Returns;
use App\Modules\CustomerReturns\Http\Controllers\CustomerReturnReportController as Reports;
use App\Modules\CustomerReturns\Http\Controllers\ReturnReasonController as Reasons;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->prefix('customer-returns')->name('customer-returns.')->group(function (): void {
    Route::get('reasons', [Reasons::class, 'index'])->name('reasons.index');
    Route::post('reasons', [Reasons::class, 'store'])->name('reasons.store');
    Route::put('reasons/{reason}', [Reasons::class, 'update'])->name('reasons.update');
    Route::get('invoices', [Returns::class, 'invoices'])->name('invoices');
    Route::get('eligible-lines', [Returns::class, 'eligibleLines'])->name('eligible-lines');

    Route::prefix('reports')->middleware('can:'.P::REPORTS_VIEW)->name('reports.')->group(function (): void {
        Route::get('dashboard', [Reports::class, 'dashboard'])->name('dashboard');
        Route::get('returns', [Reports::class, 'returns'])->name('returns');
        Route::get('pending-approval', [Reports::class, 'pendingApproval'])->name('pending-approval');
        Route::get('awaiting-receipt', [Reports::class, 'awaitingReceipt'])->name('awaiting-receipt');
        Route::get('awaiting-inspection', [Reports::class, 'awaitingInspection'])->name('awaiting-inspection');
        Route::get('awaiting-disposal', [Reports::class, 'awaitingDisposal'])->name('awaiting-disposal');
        Route::get('returns-by-reason', [Reports::class, 'byReason'])->name('by-reason');
        Route::get('returns-by-customer', [Reports::class, 'byCustomer'])->name('by-customer');
        Route::get('returns-by-product', [Reports::class, 'byProduct'])->name('by-product');
        Route::get('monthly-returns', [Reports::class, 'monthly'])->name('monthly');
        Route::get('rejected-goods', [Reports::class, 'rejectedGoods'])->name('rejected-goods');
        Route::get('dispositions', [Reports::class, 'dispositions'])->name('dispositions');
        Route::get('restocked-goods', [Reports::class, 'restocked'])->name('restocked');
        Route::get('quarantine-stock', [Reports::class, 'quarantineStock'])->name('quarantine-stock');
        Route::get('scrap-write-offs', [Reports::class, 'scrapWriteOffs'])->name('scrap-write-offs');
        Route::get('credit-notes', [Reports::class, 'creditNotes'])->name('credit-notes');
        Route::get('uncredited-returns', [Reports::class, 'uncredited'])->name('uncredited');
        Route::get('warranty-claims', [Reports::class, 'warrantyClaims'])->name('warranty-claims');
        Route::get('return-rate', [Reports::class, 'returnRate'])->name('return-rate');
    });

    Route::scopeBindings()->group(function (): void {
        Route::get('credit-notes', [Notes::class, 'index'])->name('credit-notes.index');
        Route::post('credit-notes', [Notes::class, 'store'])->middleware('idempotent')->name('credit-notes.store');
        Route::get('credit-notes/{customer_credit_note}', [Notes::class, 'show'])->name('credit-notes.show');
        Route::get('credit-notes/{customer_credit_note}/approvals', [Notes::class, 'approvals'])->name('credit-notes.approvals');
        Route::get('credit-notes/{customer_credit_note}/history', [Notes::class, 'history'])->name('credit-notes.history');
        Route::post('credit-notes/{customer_credit_note}/issue', [Notes::class, 'issue'])->middleware('idempotent')->name('credit-notes.issue');
        Route::post('credit-notes/{customer_credit_note}/cancel', [Notes::class, 'cancel'])->name('credit-notes.cancel');

        Route::get('/', [Returns::class, 'index'])->name('index');
        Route::post('/', [Returns::class, 'store'])->middleware('idempotent')->name('store');
        Route::get('{customer_return}', [Returns::class, 'show'])->name('show');
        Route::put('{customer_return}', [Returns::class, 'update'])->name('update');
        Route::get('{customer_return}/approvals', [Returns::class, 'approvals'])->name('approvals');
        Route::get('{customer_return}/history', [Returns::class, 'history'])->name('history');
        Route::post('{customer_return}/submit', [Returns::class, 'submit'])->name('submit');
        Route::post('{customer_return}/approve', [Returns::class, 'approve'])->middleware('idempotent')->name('approve');
        Route::post('{customer_return}/reject', [Returns::class, 'reject'])->name('reject');
        Route::post('{customer_return}/return-to-draft', [Returns::class, 'returnToDraft'])->name('return-to-draft');
        Route::post('{customer_return}/cancel', [Returns::class, 'cancel'])->name('cancel');
        Route::post('{customer_return}/receive', [Returns::class, 'receive'])->middleware('idempotent')->name('receive');
        Route::post('{customer_return}/inspect', [Returns::class, 'inspect'])->middleware('idempotent')->name('inspect');
        Route::post('{customer_return}/dispose', [Returns::class, 'dispose'])->middleware('idempotent')->name('dispose');
    });
});
