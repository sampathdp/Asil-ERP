<?php

use App\Modules\Sales\Http\Controllers\SalesDispatchController as Dispatches;
use App\Modules\Sales\Http\Controllers\SalesInvoiceController as Invoices;
use App\Modules\Sales\Http\Controllers\SalesLookupController as Lookup;
use App\Modules\Sales\Http\Controllers\SalesOrderController as Orders;
use App\Modules\Sales\Http\Controllers\SalesPickController as Picks;
use App\Modules\Sales\Http\Controllers\SalesQuotationController as Quotes;
use App\Modules\Sales\Http\Controllers\SalesReportController as Reports;
use App\Modules\Sales\SalesPermissions as P;
use Illuminate\Support\Facades\Route;

Route::middleware('authenticated')->prefix('sales')->name('sales.')->group(function (): void {
    Route::get('customers', [Lookup::class, 'customers'])->name('customers');
    Route::get('pricing', [Lookup::class, 'pricing'])->name('pricing');
    Route::get('availability', [Lookup::class, 'availability'])->name('availability');

    Route::scopeBindings()->group(function (): void {
        Route::get('quotations', [Quotes::class, 'index'])->name('quotations.index');
        Route::post('quotations', [Quotes::class, 'store'])->middleware('idempotent')->name('quotations.store');
        Route::get('quotations/{sales_quotation}', [Quotes::class, 'show'])->name('quotations.show');
        Route::put('quotations/{sales_quotation}', [Quotes::class, 'update'])->name('quotations.update');
        Route::get('quotations/{sales_quotation}/approvals', [Quotes::class, 'approvals'])->name('quotations.approvals');
        Route::get('quotations/{sales_quotation}/history', [Quotes::class, 'history'])->name('quotations.history');
        Route::post('quotations/{sales_quotation}/submit', [Quotes::class, 'submit'])->name('quotations.submit');
        Route::post('quotations/{sales_quotation}/approve', [Quotes::class, 'approve'])->name('quotations.approve');
        Route::post('quotations/{sales_quotation}/reject', [Quotes::class, 'reject'])->name('quotations.reject');
        Route::post('quotations/{sales_quotation}/cancel', [Quotes::class, 'cancel'])->name('quotations.cancel');
        Route::post('quotations/{sales_quotation}/send', [Quotes::class, 'send'])->name('quotations.send');
        Route::post('quotations/{sales_quotation}/accept', [Quotes::class, 'accept'])->name('quotations.accept');
        Route::post('quotations/{sales_quotation}/expire', [Quotes::class, 'expire'])->name('quotations.expire');
        Route::post('quotations/{sales_quotation}/revise', [Quotes::class, 'revise'])->name('quotations.revise');
        Route::post('quotations/{sales_quotation}/convert', [Quotes::class, 'convert'])->middleware('idempotent')->name('quotations.convert');

        Route::get('orders', [Orders::class, 'index'])->name('orders.index');
        Route::post('orders', [Orders::class, 'store'])->middleware('idempotent')->name('orders.store');
        Route::get('orders/{sales_order}', [Orders::class, 'show'])->name('orders.show');
        Route::put('orders/{sales_order}', [Orders::class, 'update'])->name('orders.update');
        Route::get('orders/{sales_order}/approvals', [Orders::class, 'approvals'])->name('orders.approvals');
        Route::get('orders/{sales_order}/history', [Orders::class, 'history'])->name('orders.history');
        Route::get('orders/{sales_order}/revisions', [Orders::class, 'revisions'])->name('orders.revisions');
        Route::post('orders/{sales_order}/submit', [Orders::class, 'submit'])->name('orders.submit');
        Route::post('orders/{sales_order}/approve', [Orders::class, 'approve'])->middleware('idempotent')->name('orders.approve');
        Route::post('orders/{sales_order}/reject', [Orders::class, 'reject'])->name('orders.reject');
        Route::post('orders/{sales_order}/return-to-draft', [Orders::class, 'returnToDraft'])->name('orders.return-to-draft');
        Route::post('orders/{sales_order}/cancel', [Orders::class, 'cancel'])->name('orders.cancel');
        Route::post('orders/{sales_order}/revise', [Orders::class, 'revise'])->middleware('idempotent')->name('orders.revise');
        Route::post('orders/{sales_order}/reserve', [Orders::class, 'reserve'])->middleware('idempotent')->name('orders.reserve');
        Route::post('orders/{sales_order}/release', [Orders::class, 'release'])->name('orders.release');
        Route::post('orders/{sales_order}/complete', [Invoices::class, 'completeOrder'])->name('orders.complete');

        Route::get('picks', [Picks::class, 'index'])->name('picks.index');
        Route::post('picks', [Picks::class, 'store'])->middleware('idempotent')->name('picks.store');
        Route::get('picks/{sales_pick}', [Picks::class, 'show'])->name('picks.show');
        Route::get('picks/{sales_pick}/approvals', [Picks::class, 'approvals'])->name('picks.approvals');
        Route::post('picks/{sales_pick}/confirm', [Picks::class, 'confirm'])->middleware('idempotent')->name('picks.confirm');
        Route::post('picks/{sales_pick}/cancel', [Picks::class, 'cancel'])->name('picks.cancel');

        Route::get('dispatches', [Dispatches::class, 'index'])->name('dispatches.index');
        Route::post('dispatches', [Dispatches::class, 'store'])->middleware('idempotent')->name('dispatches.store');
        Route::get('dispatches/{sales_dispatch}', [Dispatches::class, 'show'])->name('dispatches.show');
        Route::put('dispatches/{sales_dispatch}', [Dispatches::class, 'update'])->name('dispatches.update');
        Route::get('dispatches/{sales_dispatch}/approvals', [Dispatches::class, 'approvals'])->name('dispatches.approvals');
        Route::get('dispatches/{sales_dispatch}/history', [Dispatches::class, 'history'])->name('dispatches.history');
        Route::post('dispatches/{sales_dispatch}/cancel', [Dispatches::class, 'cancel'])->name('dispatches.cancel');
        Route::post('dispatches/{sales_dispatch}/post', [Dispatches::class, 'post'])->middleware('idempotent')->name('dispatches.post');
        Route::post('dispatches/{sales_dispatch}/reverse', [Dispatches::class, 'reverse'])->middleware('idempotent')->name('dispatches.reverse');

        Route::get('invoices', [Invoices::class, 'index'])->name('invoices.index');
        Route::post('invoices', [Invoices::class, 'store'])->middleware('idempotent')->name('invoices.store');
        Route::get('invoices/{sales_invoice}', [Invoices::class, 'show'])->name('invoices.show');
        Route::get('invoices/{sales_invoice}/approvals', [Invoices::class, 'approvals'])->name('invoices.approvals');
        Route::get('invoices/{sales_invoice}/history', [Invoices::class, 'history'])->name('invoices.history');
        Route::post('invoices/{sales_invoice}/issue', [Invoices::class, 'issue'])->middleware('idempotent')->name('invoices.issue');
        Route::post('invoices/{sales_invoice}/cancel', [Invoices::class, 'cancel'])->name('invoices.cancel');
    });

    Route::prefix('reports')->middleware('can:'.P::REPORTS_VIEW)->name('reports.')->group(function (): void {
        Route::get('dashboard', [Reports::class, 'dashboard'])->name('dashboard');
        Route::get('quotations', [Reports::class, 'quotations'])->name('quotations');
        Route::get('quotation-conversion', [Reports::class, 'quotationConversion'])->name('quotation-conversion');
        Route::get('orders', [Reports::class, 'orders'])->name('orders');
        Route::get('pending-approval', [Reports::class, 'pendingApproval'])->name('pending-approval');
        Route::get('open-orders', [Reports::class, 'openOrders'])->name('open-orders');
        Route::get('backorders', [Reports::class, 'backorders'])->name('backorders');
        Route::get('reservations', [Reports::class, 'reservations'])->name('reservations');
        Route::get('picking', [Reports::class, 'picking'])->name('picking');
        Route::get('dispatches', [Reports::class, 'dispatches'])->name('dispatches');
        Route::get('dispatched-not-invoiced', [Reports::class, 'dispatchedNotInvoiced'])->name('dispatched-not-invoiced');
        Route::get('invoices', [Reports::class, 'invoices'])->name('invoices');
        Route::get('sales-by-customer', [Reports::class, 'byCustomer'])->name('by-customer');
        Route::get('sales-by-representative', [Reports::class, 'byRepresentative'])->name('by-representative');
        Route::get('sales-by-channel', [Reports::class, 'byChannel'])->name('by-channel');
        Route::get('sales-by-product', [Reports::class, 'byProduct'])->name('by-product');
        Route::get('monthly-sales', [Reports::class, 'monthly'])->name('monthly');
        Route::get('price-overrides', [Reports::class, 'priceOverrides'])->name('price-overrides');
        Route::get('credit-overrides', [Reports::class, 'creditOverrides'])->name('credit-overrides');
    });
});
