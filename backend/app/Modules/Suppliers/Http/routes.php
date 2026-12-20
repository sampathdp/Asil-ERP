<?php

use App\Modules\Suppliers\Http\Controllers\SupplierAccountController as Account;
use App\Modules\Suppliers\Http\Controllers\SupplierBankAccountController as Bank;
use App\Modules\Suppliers\Http\Controllers\SupplierContactController as Contacts;
use App\Modules\Suppliers\Http\Controllers\SupplierController as S;
use App\Modules\Suppliers\Http\Controllers\SupplierDocumentController as Documents;
use App\Modules\Suppliers\Http\Controllers\SupplierReportController as Reports;
use App\Modules\Suppliers\Http\Controllers\SupplierTermsController as Terms;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->prefix('suppliers')->group(function (): void {
    // Fixed paths first, so they are never read as a supplier id.
    Route::get('/', [S::class, 'index'])->name('suppliers.index');
    Route::post('/', [S::class, 'store'])->middleware('idempotent')->name('suppliers.store');
    Route::get('summary', [S::class, 'summary'])->name('suppliers.summary');

    Route::prefix('reports')->group(function (): void {
        Route::get('summary', [Reports::class, 'summary'])->name('suppliers.reports.summary');
        Route::get('status', [Reports::class, 'status'])->name('suppliers.reports.status');
        Route::get('type-country', [Reports::class, 'typeCountry'])->name('suppliers.reports.type-country');
        Route::get('listing', [Reports::class, 'listing'])->name('suppliers.reports.listing');
    });

    Route::get('{supplier}', [S::class, 'show'])->name('suppliers.show');
    Route::put('{supplier}', [S::class, 'update'])->name('suppliers.update');
    Route::get('{supplier}/history', [S::class, 'history'])->name('suppliers.history');
    Route::get('{supplier}/approval-history', [S::class, 'approvalHistory'])->name('suppliers.approval-history');

    foreach (['submit', 'resubmit', 'approve', 'reject', 'activate', 'deactivate'] as $transition) {
        Route::post("{supplier}/{$transition}", [S::class, $transition])->name("suppliers.{$transition}");
    }

    // Everything below belongs to one supplier: scoped bindings make a contact,
    // document or bank account of ANOTHER supplier a 404.
    Route::scopeBindings()->prefix('{supplier}')->group(function (): void {
        Route::get('contacts', [Contacts::class, 'index'])->name('suppliers.contacts.index');
        Route::post('contacts', [Contacts::class, 'store'])->middleware('idempotent')->name('suppliers.contacts.store');
        Route::put('contacts/{contact}', [Contacts::class, 'update'])->name('suppliers.contacts.update');
        Route::post('contacts/{contact}/primary', [Contacts::class, 'primary'])->name('suppliers.contacts.primary');
        Route::post('contacts/{contact}/activate', [Contacts::class, 'activate'])->name('suppliers.contacts.activate');
        Route::post('contacts/{contact}/deactivate', [Contacts::class, 'deactivate'])->name('suppliers.contacts.deactivate');

        Route::get('documents', [Documents::class, 'index'])->name('suppliers.documents.index');
        Route::post('documents', [Documents::class, 'store'])->middleware('idempotent')->name('suppliers.documents.store');
        Route::post('documents/{document}/remove', [Documents::class, 'remove'])->name('suppliers.documents.remove');
        Route::get('documents/{document}/download', [Documents::class, 'download'])->name('suppliers.documents.download');

        Route::get('terms', [Terms::class, 'show'])->name('suppliers.terms.show');
        Route::get('terms/history', [Terms::class, 'history'])->name('suppliers.terms.history');
        Route::put('terms', [Terms::class, 'update'])->middleware('idempotent')->name('suppliers.terms.update');

        Route::get('bank-accounts', [Bank::class, 'index'])->name('suppliers.bank-accounts.index');
        Route::post('bank-accounts', [Bank::class, 'store'])->middleware('idempotent')->name('suppliers.bank-accounts.store');
        Route::put('bank-accounts/{bankAccount}', [Bank::class, 'update'])->name('suppliers.bank-accounts.update');
        Route::post('bank-accounts/{bankAccount}/default', [Bank::class, 'makeDefault'])->name('suppliers.bank-accounts.default');
        Route::post('bank-accounts/{bankAccount}/activate', [Bank::class, 'activate'])->name('suppliers.bank-accounts.activate');
        Route::post('bank-accounts/{bankAccount}/deactivate', [Bank::class, 'deactivate'])->name('suppliers.bank-accounts.deactivate');

        Route::get('account', [Account::class, 'show'])->name('suppliers.account.show');
        Route::put('account', [Account::class, 'update'])->name('suppliers.account.update');
        Route::get('account/balance', [Account::class, 'balance'])->name('suppliers.account.balance');
        Route::get('account/transactions', [Account::class, 'transactions'])->name('suppliers.account.transactions');
        Route::get('account/statement', [Account::class, 'statement'])->name('suppliers.account.statement');
    });
});
