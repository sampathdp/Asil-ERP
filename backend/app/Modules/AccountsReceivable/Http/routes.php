<?php

use App\Modules\AccountsReceivable\Http\Controllers\AccountController as Accounts;
use App\Modules\AccountsReceivable\Http\Controllers\PaymentController as Payments;
use App\Modules\AccountsReceivable\Http\Controllers\PostingController as Postings;
use App\Modules\AccountsReceivable\Http\Controllers\ReportController as Reports;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->prefix('accounts-receivable')->name('accounts-receivable.')->group(function (): void {
    Route::scopeBindings()->group(function (): void {
        Route::get('dashboard', [Accounts::class, 'dashboard'])->name('dashboard');

        Route::get('customers', [Accounts::class, 'index'])->name('customers.index');
        Route::get('customers/{customer}', [Accounts::class, 'show'])->name('customers.show');
        Route::get('customers/{customer}/transactions', [Accounts::class, 'transactions'])->name('customers.transactions');
        Route::get('customers/{customer}/entries', [Accounts::class, 'entries'])->name('customers.entries');
        Route::get('customers/{customer}/invoices', [Accounts::class, 'invoices'])->name('customers.invoices');
        Route::get('customers/{customer}/statement', [Accounts::class, 'statement'])->name('customers.statement');
        Route::get('customers/{customer}/ageing', [Accounts::class, 'ageing'])->name('customers.ageing');

        Route::get('pending-invoices', [Postings::class, 'pendingInvoices'])->name('pending-invoices');
        Route::post('invoices/post-pending', [Postings::class, 'postPending'])->name('invoices.post-pending');
        Route::post('invoices/{sales_invoice}/post', [Postings::class, 'postInvoice'])->middleware('idempotent')->name('invoices.post');
        Route::post('invoices/{sales_invoice}/reverse', [Postings::class, 'reverseInvoice'])->name('invoices.reverse');

        Route::get('credit-notes', [Postings::class, 'creditNotes'])->name('credit-notes.index');
        Route::post('credit-notes/{credit_note}/post', [Postings::class, 'postCreditNote'])->middleware('idempotent')->name('credit-notes.post');
        Route::get('credit-postings', [Postings::class, 'postings'])->name('credit-postings.index');
        Route::get('credit-postings/{posting}', [Postings::class, 'showPosting'])->name('credit-postings.show');
        Route::post('credit-postings/{posting}/reverse', [Postings::class, 'reversePosting'])->name('credit-postings.reverse');
        Route::post('credit-postings/{posting}/allocate', [Postings::class, 'allocatePosting'])->middleware('idempotent')->name('credit-postings.allocate');

        Route::get('adjustments', [Postings::class, 'adjustments'])->name('adjustments.index');
        Route::post('adjustments', [Postings::class, 'storeAdjustment'])->middleware('idempotent')->name('adjustments.store');
        Route::post('adjustments/{adjustment}/approve', [Postings::class, 'approveAdjustment'])->name('adjustments.approve');
        Route::post('adjustments/{adjustment}/reject', [Postings::class, 'rejectAdjustment'])->name('adjustments.reject');

        Route::get('payments', [Payments::class, 'index'])->name('payments.index');
        Route::post('payments', [Payments::class, 'store'])->middleware('idempotent')->name('payments.store');
        Route::get('payments/{payment}', [Payments::class, 'show'])->name('payments.show');
        Route::put('payments/{payment}', [Payments::class, 'update'])->name('payments.update');
        Route::get('payments/{payment}/events', [Payments::class, 'events'])->name('payments.events');
        Route::post('payments/{payment}/submit', [Payments::class, 'submit'])->name('payments.submit');
        Route::post('payments/{payment}/verify', [Payments::class, 'verify'])->middleware('idempotent')->name('payments.verify');
        Route::post('payments/{payment}/reject', [Payments::class, 'reject'])->name('payments.reject');
        Route::post('payments/{payment}/reverse', [Payments::class, 'reverse'])->name('payments.reverse');
        Route::get('payments/{payment}/eligible-invoices', [Payments::class, 'eligibleInvoices'])->name('payments.eligible-invoices');
        Route::post('payments/{payment}/allocations', [Payments::class, 'allocate'])->middleware('idempotent')->name('payments.allocate');
        Route::post('payments/{payment}/allocations/{allocation}/release', [Payments::class, 'releaseAllocation'])->name('payments.allocations.release');
        Route::get('payments/{payment}/receipt', [Payments::class, 'receipt'])->name('payments.receipt');
        Route::post('payments/{payment}/receipt/print', [Payments::class, 'printReceipt'])->name('payments.receipt.print');

        Route::get('bank-transfers', [Payments::class, 'bankTransfers'])->name('bank-transfers.index');
        Route::get('collections', [Payments::class, 'collections'])->name('collections.index');
        Route::get('discrepancies', [Payments::class, 'discrepancies'])->name('discrepancies.index');
        Route::post('discrepancies/{discrepancy}/resolve', [Payments::class, 'resolveDiscrepancy'])->name('discrepancies.resolve');

        Route::get('cheques', [Payments::class, 'cheques'])->name('cheques.index');
        Route::get('cheques/{cheque}', [Payments::class, 'showCheque'])->name('cheques.show');
        Route::put('cheques/{cheque}', [Payments::class, 'updateCheque'])->name('cheques.update');
        Route::post('cheques/{cheque}/deposit', [Payments::class, 'depositCheque'])->name('cheques.deposit');
        Route::post('cheques/{cheque}/clear', [Payments::class, 'clearCheque'])->middleware('idempotent')->name('cheques.clear');
        Route::post('cheques/{cheque}/dishonour', [Payments::class, 'dishonourCheque'])->name('cheques.dishonour');

        Route::get('reports', [Reports::class, 'index'])->name('reports.index');
        Route::get('reports/{report}', [Reports::class, 'show'])->name('reports.show');
    });
});
